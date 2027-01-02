<?php
/**
 * Bounded provider field presentation maps and scoped overlay CSS.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTree;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Static_Site_Importer_Entity_Materializer_Registry' ) ) {
	require_once __DIR__ . '/class-static-site-importer-entity-materializer-registry.php';
}


if ( ! class_exists( 'Static_Site_Importer_Form_Fallback_Contract' ) ) {
	require_once __DIR__ . '/class-static-site-importer-form-fallback-contract.php';
}

/**
 * Compiles readable form field presentation into bounded, scoped overlay CSS.
 *
 * @phpstan-type Surface array{prefix:string,css:array{key:string,label:string,rule:string},context:array{key:string,label:string,rule:string},control_container_chrome:bool,front_end_form_dom:bool,form_box_initials:array<string,string>,native_passthrough:array<string,string>,form_passthrough:array<int,array{suffix:string,declarations:string,strategy:string}>,form_layout_host:array{declarations:string,strategy:string}|null,field_control:array{suffix:string,properties:array<int,string>}|null,container_passthrough:array<int,array{suffix:string,declarations:string,strategy:string}>,form_item:array{suffix:string,strategy:string}}
 * A compile pass accumulates one surface's declared surface, scope, targets,
 * presentation targets, rules, chrome, operations, losses and context CSS.
 *
 * @phpstan-type Surface_Pass array<string,mixed>
 */
class Static_Site_Importer_Form_Presentation_Overlay {
	private const SCOPE = Static_Site_Importer_Form_Fallback_Contract::SCOPE_PATTERN;
	private const NODE  = Static_Site_Importer_Form_Fallback_Contract::NODE_PATTERN;

	public const MAP_SCHEMA             = 'generic/provider-layout-target-map/v1';
	public const OVERLAY_SCHEMA         = 'static-site-importer/provider-layout-overlay/v1';
	private const BASE_OVERLAY_BYTES    = 16384;
	private const BYTES_PER_MAPPED_NODE = 1024;
	private const MAX_OVERLAY_BYTES     = 65536;
	/** Authored values such as system font stacks exceed a few hundred bytes; bounded like the producer contract. */
	private const MAX_PRESENTATION_VALUE_BYTES = 1024;
	/** A choice proxy glyph image: `url("data:image/svg+xml,<percent-encoded standalone SVG>")`. */
	private const GLYPH_IMAGE           = 'url\("data:image\/svg\+xml,([A-Za-z0-9%._~-]{1,12288})"\)';
	private const MAX_GLYPH_IMAGE_BYTES = 12320;
	// A source stylesheet can author a media feature with the legacy `min-width:`/
	// `max-width:` prefix syntax or the modern comparison range syntax
	// (`width >= 40rem`) - Tailwind v4 emits every default breakpoint with the
	// latter. Both spellings resolve to the same condition, so both are admitted.
	// Builders such as Squarespace pair a width with the viewport's orientation.
	private const MEDIA_FEATURE = '\((?:(?:min|max)-(?:width|height): ?[0-9]+(?:\.[0-9]+)?(?:px|em|rem|vw|vh)|(?:width|height) ?(?:>=|<=|>|<) ?[0-9]+(?:\.[0-9]+)?(?:px|em|rem|vw|vh)|orientation: ?(?:portrait|landscape))\)';
	// Builders such as Wix state a range as `screen and (min-width: 1px) and (max-width: 750px)`.
	private const MEDIA_FEATURE_QUERY = '(?:screen and )?' . self::MEDIA_FEATURE . '(?: and ' . self::MEDIA_FEATURE . '){0,3}';

	/** Property families whose members set each other through shorthand or logical forms. */
	private const PROPERTY_FAMILY_ALIASES = array(
		'top'     => 'inset',
		'right'   => 'inset',
		'bottom'  => 'inset',
		'left'    => 'inset',
		'row'     => 'gap',
		'column'  => 'gap',
		'columns' => 'gap',
		'place'   => 'align',
		'justify' => 'align',
		'inline'  => 'width',
		'block'   => 'height',
	);

	public const SURFACE_FRONT_END = 'front_end';
	public const SURFACE_EDITOR    = 'editor';

	/** Capabilities a provider target needs for the overlay to own its full layout. */
	public const LAYOUT_CAPABILITIES = array( 'container_layout', 'direct_child_layout', 'item_layout', 'responsive_layout' );

	/** Excludes an element that saves its own text colour (a submit link, a phone input in the editor) from imported colour. */
	private const TEXT_COLOR_GUARD = ':not(.has-text-color)';
	/** Scoped targets available without a provider-specific DOM grammar. */
	private const PORTABLE_TARGET = '(?: > [a-z][a-z0-9-]*(?:\.[a-zA-Z][a-zA-Z0-9_-]{0,79})*| \.ssi-source-field-list| \.ssi-context-[a-f0-9]{12}| (?:input)?\.' . self::NODE . '(?:-(?:wrap|destination-[a-z][a-z0-9-]{0,31}))?(?: > label| > \.wp-block-button__link(?: > span)?| select)?| \.ssi-source-choice-label--' . self::NODE . ')?';

	/** Front-end and editor field-presentation surfaces. */
	private const SURFACES = array(
		self::SURFACE_FRONT_END => array(
			'prefix'                   => '',
			'css'                      => array(
				'key'   => 'css',
				'label' => 'provider layout overlay',
				'rule'  => 'compiled',
			),
			'context'                  => array(
				'key'   => 'context_css',
				'label' => 'form context fallback',
				'rule'  => 'compiled',
			),
			'control_container_chrome' => false,
			'front_end_form_dom'       => true,
			'form_box_initials'        => array(),
			'native_passthrough'       => array(),
			'form_passthrough'         => array(),
			'form_layout_host'         => null,
			'field_control'            => null,
			'container_passthrough'    => array(),
			'form_item'                => array(
				'suffix'   => '',
				'strategy' => 'provider_form_item_sizing',
			),
		),
		self::SURFACE_EDITOR    => array(
			'prefix'                   => '.editor-styles-wrapper ',
			'css'                      => array(
				'key'   => 'editor_css',
				'label' => 'editor control chrome',
				'rule'  => 'editor',
			),
			'context'                  => array(
				'key'   => 'editor_context_css',
				'label' => 'editor form context fallback',
				'rule'  => 'context',
			),
			'control_container_chrome' => true,
			'front_end_form_dom'       => false,
			'form_box_initials'        => array( 'box_sizing' => 'content-box' ),
			'native_passthrough'       => array(
				' .ssi-native-control-shell' => 'display:contents',
				'.ssi-native-form-topology'  => 'padding:0;border:0',
			),
			'form_passthrough'         => array(),
			'form_layout_host'         => array(
				'declarations' => 'display:flex;flex-wrap:wrap;justify-content:flex-start;align-items:flex-start',
				'strategy'     => 'provider_editor_form_layout_host',
			),
			'field_control'            => null,
			'container_passthrough'    => array(),
			'form_item'                => array(
				'suffix'   => '',
				'strategy' => 'provider_form_item_sizing',
			),
		),
	);

	/** @return array{map?:array<string,mixed>,error?:string} */
	public static function validate_map( mixed $map, array $graph ): array {
		if ( ! is_array( $map ) || self::MAP_SCHEMA !== ( $map['schema'] ?? null ) || ! is_string( $map['provider'] ?? null ) || ! preg_match( '/^[a-z][a-z0-9_-]{0,31}$/D', $map['provider'] ) || ! is_string( $map['scope'] ?? null ) || ! preg_match( '/^\.' . self::SCOPE . '$/D', $map['scope'] ) || ! is_array( $map['targets'] ?? null ) || ! array_is_list( $map['targets'] ) || count( $map['targets'] ) > 128 || ! is_array( $map['presentation_targets'] ?? array() ) || ! array_is_list( $map['presentation_targets'] ?? array() ) || count( $map['presentation_targets'] ?? array() ) > 128 || array_diff( array_keys( $map ), array( 'schema', 'provider', 'scope', 'targets', 'presentation_targets' ) ) ) {
			return array( 'error' => 'provider layout target map is not a bounded canonical map.' );
		}
		$nodes = array();
		foreach ( $graph['nodes'] ?? array() as $node ) {
			if ( is_array( $node ) && is_string( $node['id'] ?? null ) ) {
				$nodes[ $node['id'] ] = true;
			}
		}
		$seen    = array();
		$targets = array();
		foreach ( $map['targets'] as $target ) {
			if ( ! is_array( $target ) || array_diff( array_keys( $target ), array( 'node', 'selector', 'capabilities' ) ) || ! is_string( $target['node'] ?? null ) || ! isset( $nodes[ $target['node'] ] ) || isset( $seen[ $target['node'] ] ) || ! is_string( $target['selector'] ?? null ) || ! self::safe_selector( $target['selector'], $map['scope'] ) || ! is_array( $target['capabilities'] ?? null ) || ! array_is_list( $target['capabilities'] ) || array_diff( $target['capabilities'], self::LAYOUT_CAPABILITIES ) ) {
				return array( 'error' => 'provider layout target map contains an unsafe target.' );
			}
			$seen[ $target['node'] ] = true;
			$targets[]               = array(
				'node'         => $target['node'],
				'selector'     => $target['selector'],
				'capabilities' => array_values( array_unique( $target['capabilities'] ) ),
			);
		}
		$presentation_targets = array();
		$seen_presentations   = array();
		foreach ( $map['presentation_targets'] ?? array() as $target ) {
			if ( ! is_array( $target ) || ! is_int( $target['index'] ?? null ) || $target['index'] < 0 || $target['index'] >= 128 || isset( $seen_presentations[ $target['index'] ] ) ) {
				return array( 'error' => 'provider presentation target map contains an unsafe target.' );
			}
			$destinations = $target['destinations'] ?? array();
			if ( ! self::has_only_keys( $target, array( 'index', 'control', 'label', 'destinations' ) ) || ! is_array( $destinations ) || ! array_is_list( $destinations ) || empty( $destinations ) || count( $destinations ) > 16 ) {
				return array( 'error' => 'provider presentation target map contains an unsafe target.' );
			}
			$clean = array(
				'index'        => $target['index'],
				'destinations' => array(),
			);
			foreach ( $destinations as $destination ) {
				if ( ! is_array( $destination ) || ! self::has_only_keys( $destination, array( 'role', 'selector', 'checked', 'properties', 'aliases', 'resets', 'priority', 'dropdown' ) ) || ! in_array( $destination['dropdown'] ?? true, array( true ), true ) || ( isset( $destination['checked'] ) && ( ! is_string( $destination['checked'] ) || ! self::safe_selector( $destination['checked'], $map['scope'] ) ) ) || ! in_array( $destination['priority'] ?? '', array( '', 'important' ), true ) || ! in_array( $destination['role'] ?? null, array( 'control', 'control_box', 'label', 'group_caption', 'required_marker', 'control_container' ), true ) || ! is_string( $destination['selector'] ?? null ) || ! self::safe_selector( $destination['selector'], $map['scope'] ) || ! is_array( $destination['properties'] ?? null ) || ! array_is_list( $destination['properties'] ) || ( empty( $destination['properties'] ) && empty( $destination['resets'] ) ) || count( $destination['properties'] ) > count( self::presentation_property_map() ) || array_diff( $destination['properties'], array_keys( self::presentation_property_map() ) ) || ! self::safe_presentation_aliases( $destination['aliases'] ?? array(), $destination['properties'] ) || ! self::safe_presentation_resets( $destination['resets'] ?? array() ) ) {
					return array( 'error' => 'provider presentation target map contains an unsafe destination.' );
				}
				$clean['destinations'][] = array_filter( array(
					'role'       => $destination['role'],
					'selector'   => $destination['selector'],
					'checked'    => $destination['checked'] ?? null,
					'properties' => array_values( array_unique( $destination['properties'] ) ),
					'aliases'    => empty( $destination['aliases'] ) ? null : $destination['aliases'],
					'resets'     => empty( $destination['resets'] ) ? null : $destination['resets'],
					'priority'   => $destination['priority'] ?? null,
					'dropdown'   => $destination['dropdown'] ?? null,
				), static fn( $value ): bool => null !== $value );
			}
			$seen_presentations[ $target['index'] ] = true;
			$presentation_targets[]                 = $clean;
		}
		return array(
			'map' => array(
				'schema'               => self::MAP_SCHEMA,
				'provider'             => $map['provider'],
				'scope'                => $map['scope'],
				'targets'              => $targets,
				'presentation_targets' => $presentation_targets,
			),
		);
	}

	/**
	 * Compile one declared surface of the overlay from that surface's own target map.
	 *
	 * The pass builds only the requested surface's rules, each addressed through
	 * the surface prefix where it is built. `overlay` carries the surface's own
	 * artifacts in the canonical overlay shape; `css` is the front-end stylesheet.
	 *
	 * @param array<string,mixed>     $graph              Provider layout graph.
	 * @param mixed                   $map                The surface's provider layout target map.
	 * @param array<string,mixed>     $presentation_graph Validated presentation graph.
	 * @param string                  $surface            A declared surface name (see SURFACES).
	 * @return array{overlay:array<string,mixed>,css:string,operations:array<int,array<string,mixed>>,losses:array<int,array<string,mixed>>}
	 */
	public static function compile( array $graph, mixed $map, array $presentation_graph = array(), string $surface = self::SURFACE_FRONT_END ): array {
		$declared      = self::surface( $surface );
		$validated     = self::validate_map( $map, $graph );
		$validated_map = $validated['map'] ?? null;
		if ( isset( $validated['error'] ) || ! is_array( $validated_map ) || ! isset( $validated_map['targets'] ) || ! is_array( $validated_map['targets'] ) ) {
			return self::failed_compile( $validated['error'] ?? 'provider layout target map could not be normalized.' );
		}
		$pass = self::open_pass( $declared, $validated_map );
		self::compile_form_item_facts( $pass, $graph );
		self::compile_control_containers( $pass, $presentation_graph );
		$base_presented = self::compile_controls( $pass, $presentation_graph );
		self::compile_variant_resets( $pass, $presentation_graph, $base_presented );
		self::compile_presentation_variants( $pass, $presentation_graph );
		return self::close_pass( $pass );
	}

	/**
	 * Compile field presentation on the front end and in the editor. The front
	 * end may omit facts its live source rules already carry.
	 */
	public static function compile_surfaces( array $graph, mixed $front_map, mixed $editor_map, array $presentation_graph = array(), ?array $front_presentation_graph = null ): array {
		$front  = self::compile( $graph, $front_map, $front_presentation_graph ?? $presentation_graph, self::SURFACE_FRONT_END );
		$editor = self::compile( $graph, $editor_map, $presentation_graph, self::SURFACE_EDITOR );
		$losses = array_merge( $editor['losses'], $front['losses'] );
		if ( array() === $front['overlay'] ) {
			return array(
				'overlay'    => array(),
				'css'        => '',
				'operations' => $front['operations'],
				'losses'     => $losses,
			);
		}
		return array(
			'overlay'    => self::overlay(
				array(
					'css'                => $front['css'],
					'editor_css'         => self::artifact( $editor['overlay'], 'editor_css' ),
					'context_css'        => self::artifact( $front['overlay'], 'context_css' ),
					'editor_context_css' => self::artifact( $editor['overlay'], 'editor_context_css' ),
				)
			),
			'css'        => $front['css'],
			'operations' => $front['operations'],
			'losses'     => $losses,
		);
	}

	/**
	 * Open one surface's compile pass: its targets, its context fallback, and the
	 * rule, chrome, operation, and loss lists every phase appends to.
	 *
	 * @param array                   $declared          Declared surface (see SURFACES).
	 * @param array<string,mixed>     $validated_map     Validated target map.
	 * @return Surface_Pass
	 * @phpstan-param Surface $declared
	 */
	private static function open_pass( array $declared, array $validated_map ): array {
		$targets = array();
		foreach ( $validated_map['targets'] as $target ) {
			$targets[ $target['node'] ] = $target;
		}
		$operations     = array();
		$context_losses = array();
		$context_css    = '';
		return array(
			'declared'             => $declared,
			'scope'                => $validated_map['scope'],
			'targets'              => $targets,
			'presentation_targets' => array_column( $validated_map['presentation_targets'] ?? array(), null, 'index' ),
			'rules'                => array(),
			'chrome'               => array(),
			// Base flex growth per control index, which responsive patches inherit.
			'control_flex_grow'    => array(),
			'control_flex_item'    => array(),
			'operations'           => $operations,
			// Receipt contract: every pass records the context fallback losses once
			// per context artifact the overlay carries (front end and editor).
			'losses'               => array_merge( $context_losses, $context_losses ),
			'context_css'          => $context_css,
		);
	}

	/**
	 * Give the provider wrapper the source parent positions the form's own
	 * item and sizing facts.
	 *
	 * The readable path keeps the source markup, so the source box still
	 * receives every fact the source stylesheet binds to its classes. But the
	 * provider wrappers between the source parent and that box now hold the
	 * box's old slot in the parent's flex or grid layout: the outermost
	 * wrapper is the item, and it carries none of the source form's sizing,
	 * so a centered or stretched parent shrinks it and a `width:100%` source
	 * box resolves against the shrunken box. The outermost wrapper therefore
	 * takes the source form element's own item and sizing facts; the wrappers
	 * inside it fill it. The provider's own form css forces the source box
	 * against the wrapper (`width:100%`), so the box no longer carries a
	 * usable width of its own on these surfaces and the wrapper must take
	 * even fixed lengths. The form's vertical length margins move to the
	 * wrappers too: inside the provider's flex form body they cannot collapse
	 * through the source parent, so a form pulled up by a negative top margin
	 * no longer pulls its parent's background up with it. The box keeps none
	 * of its own, or the margin would apply twice. The wrappers between the
	 * source parent and the flex body are plain blocks, so their equal margins
	 * collapse into one. The horizontal margins follow only when they are
	 * `auto`, which centers the wrapper exactly like the source box while the
	 * box's own auto margins, inside a wrapper already sized to it, have no
	 * free space left to consume.
	 *
	 * @param array               $pass  Compile pass.
	 * @param array<string,mixed> $graph Provider layout graph.
	 * @phpstan-param Surface_Pass $pass
	 */
	private static function compile_form_item_facts( array &$pass, array $graph ): void {
		$node = null;
		foreach ( is_array( $graph['nodes'] ?? null ) ? $graph['nodes'] : array() as $candidate ) {
			if ( is_array( $candidate ) && 'form' === ( $candidate['id'] ?? null ) && is_array( $candidate['layout'] ?? null ) ) {
				$node = $candidate;
				break;
			}
		}
		if ( null === $node ) {
			return;
		}
		if ( ! $pass['declared']['front_end_form_dom'] ) {
			// The provider's editor stylesheet sets its inner list 16px below
			// the form's place; the published form has no such gap.
			$pass['rules'][] = self::surface_selector( $pass['declared']['prefix'], self::authoritative_presentation_selector( $pass['scope'] . ' > div.jetpack-contact-form' ) ) . '{margin-top:0!important}';
		}
		$base_hidden = null !== self::form_hidden_fact( $node['layout'] );
		$box         = is_string( $node['box'] ?? null ) ? $node['box'] : null;
		if ( null !== $box ) {
			// The replaced wrapper keeps its source classes inside the provider
			// container, where a percentage would apply a second time.
			$rule            = self::surface_selector( $pass['declared']['prefix'], self::authoritative_presentation_selector( $pass['scope'] . $box ) ) . '{width:auto!important;max-width:none!important}';
			$pass['rules'][] = $rule;
			if ( ! $pass['declared']['front_end_form_dom'] ) {
				// The editor repeats the form's class on an element inside its
				// block wrapper; only the wrapper takes the row share.
				$pass['rules'][] = self::surface_selector( $pass['declared']['prefix'], self::authoritative_presentation_selector( $pass['scope'] . ' > div.jetpack-contact-form' ) ) . '{width:auto!important;max-width:none!important}';
			}
		}
		self::compile_form_item_rule( $pass, $node['layout'], null, $base_hidden, $box );
		foreach ( $graph['variants'] ?? array() as $variant ) {
			if ( 'form' !== ( $variant['node'] ?? null ) || ! is_array( $variant['layout_patch'] ?? null ) ) {
				continue;
			}
			$condition = self::canonical_condition( $variant['condition'] ?? null );
			if ( self::is_media_all( $condition ) ) {
				$condition = null;
			} elseif ( ! self::safe_condition( $condition ) || 'state' === ( $condition['kind'] ?? null ) ) {
				continue;
			}
			self::compile_form_item_rule( $pass, $variant['layout_patch'], $condition, $base_hidden, $box );
		}
	}

	/**
	 * The producer `hidden` fact a form's resolved layout carries, in the form
	 * fallback contract's vocabulary: a source form that resolves to
	 * `display:none` generates no box at all.
	 *
	 * @param array<string,mixed> $layout Source form layout facts.
	 * @return array{property:string,value:string}|null
	 */
	private static function form_hidden_fact( array $layout ): ?array {
		return Static_Site_Importer_Form_Fallback_Contract::context_hidden(
			array(
				'property' => 'display',
				'value'    => $layout['display'] ?? null,
			)
		);
	}

	/**
	 * Emit the same bounded item facts for base layout and conditional patches.
	 *
	 * @param array                  $pass      Compile pass.
	 * @param array<string,string>   $layout    Source item facts.
	 * @param array<string,mixed>|null $condition Variant condition.
	 * @param bool                     $base_hidden Whether the base layout hides the form.
	 * @param string|null              $box         Selector suffix of the replaced box, or null for the form's own.
	 * @phpstan-param Surface_Pass $pass
	 */
	private static function compile_form_item_rule( array &$pass, array $layout, ?array $condition = null, bool $base_hidden = false, ?string $box = null ): void {
		$declared     = $pass['declared'];
		$map          = self::form_item_fact_map();
		$declarations = array();
		// The source form generates no box, so the outermost provider wrapper
		// standing in its slot must generate none either; a 0-high wrapper still
		// takes a grid row or flex slot and the parent's gap. Only the rendered
		// front end hides: the editor keeps the form visible and editable. A
		// condition that shows a base-hidden form restores the wrapper's box.
		if ( $declared['front_end_form_dom'] && isset( $layout['display'] ) ) {
			if ( null !== self::form_hidden_fact( $layout ) ) {
				$declarations[] = 'display:none';
			} elseif ( $base_hidden && null !== $condition ) {
				$declarations[] = 'display:block';
			}
		}
		$box_resets = array();
		foreach ( array_intersect_key( $layout, $map ) as $fact => $value ) {
			$vertical = in_array( $fact, array( 'margin_top', 'margin_bottom' ), true );
			// Horizontal length margins would arrive twice, once here and once
			// through the box's own copy of the source stylesheet; only the
			// free-space kind can be restated safely, and it only consumes free
			// space once. Vertical length margins move off the box instead; a
			// vertical `auto` is 0 in the source's block flow.
			if ( str_starts_with( (string) $fact, 'margin_' ) && ( $vertical ? 'auto' === $value : 'auto' !== $value ) ) {
				continue;
			}
			// A fixed height stays on the source box; a share of the parent's height
			// has nothing to refer to there, inside the provider's own elements.
			if ( in_array( $fact, array( 'height', 'min_height' ), true ) && ! str_ends_with( (string) $value, '%' ) ) {
				continue;
			}
			if ( ! self::safe_value( (string) $fact, $value ) ) {
				continue;
			}
			$declarations[] = $map[ $fact ] . ':' . $value;
			if ( $vertical ) {
				$box_resets[] = $map[ $fact ] . ':0!important';
			} elseif ( str_starts_with( (string) $fact, 'margin_' ) ) {
				// The box is an item of the provider's flex form body, and core's
				// `.is-layout-flex > *{margin:0}` outranks the box's own margin.
				$box_resets[] = $map[ $fact ] . ':auto!important';
			}
		}
		if ( array() === $declarations ) {
			return;
		}
		$target          = $pass['scope'] . $declared['form_item']['suffix'];
		$rule            = self::surface_selector( $declared['prefix'], self::authoritative_presentation_selector( $target ) ) . '{' . implode( ';', $declarations ) . '}';
		$pass['rules'][] = null === $condition ? $rule : self::conditional_rule( $condition, $rule );
		if ( array() !== $box_resets ) {
			// The source form's box, directly inside the provider's form body.
			$rule            = self::surface_selector( $declared['prefix'], self::authoritative_presentation_selector( $pass['scope'] . ( $box ?? ' > div.wp-block-group' ) ) ) . '{' . implode( ';', $box_resets ) . '}';
			$pass['rules'][] = null === $condition ? $rule : self::conditional_rule( $condition, $rule );
		}
		$pass['operations'][] = array(
			'dimension'   => 'layout',
			'strategy'    => $declared['form_item']['strategy'],
			'target_hash' => hash( 'sha256', $target ),
		);
	}

	/**
	 * The source form element's own flex/grid-item and sizing facts the
	 * provider wrapper standing at its position must carry, mapped to their
	 * css properties.
	 *
	 * @return array<string,string>
	 */
	private static function form_item_fact_map(): array {
		return array(
			'width'         => 'width',
			'max_width'     => 'max-width',
			'min_width'     => 'min-width',
			'height'        => 'height',
			'min_height'    => 'min-height',
			'margin_top'    => 'margin-top',
			'margin_right'  => 'margin-right',
			'margin_bottom' => 'margin-bottom',
			'margin_left'   => 'margin-left',
			'flex'          => 'flex',
			'flex_grow'     => 'flex-grow',
			'flex_shrink'   => 'flex-shrink',
			'flex_basis'    => 'flex-basis',
			'order'         => 'order',
			'align_self'    => 'align-self',
			'justify_self'  => 'justify-self',
			'column'        => 'grid-column',
			'row'           => 'grid-row',
			'area'          => 'grid-area',
		);
	}

	/**
	 * Close a pass: compact its rules, bound its artifacts, and build the result.
	 *
	 * @param array $pass Compile pass.
	 * @return array{overlay:array<string,mixed>,css:string,operations:array<int,array<string,mixed>>,losses:array<int,array<string,mixed>>}
	 * @phpstan-param Surface_Pass $pass
	 */
	private static function close_pass( array $pass ): array {
		$declared = $pass['declared'];
		// Keep repeated rules until compaction can check intervening cascade barriers.
		$rules = self::compact_rules( array_merge( $pass['chrome'], $pass['rules'] ) );
		$css   = empty( $rules ) ? '' : '/* Static Site Importer ' . $declared['css']['label'] . ': ' . substr( hash( 'sha256', implode( "\n", $rules ) ), 0, 12 ) . " */\n" . implode( "\n", $rules ) . "\n";
		if ( strlen( $css ) + strlen( $pass['context_css'] ) > self::overlay_byte_limit( $css ) ) {
			return self::failed_compile( 'provider layout overlay exceeds its bounded size.' );
		}
		$artifacts = array(
			$declared['css']['key']     => $css,
			$declared['context']['key'] => $pass['context_css'],
		);
		return array(
			'overlay'    => self::overlay( $artifacts ),
			'css'        => $artifacts['css'] ?? '',
			'operations' => $pass['operations'],
			'losses'     => $pass['losses'],
		);
	}

	/**
	 * The presentation destinations a control index maps for one role.
	 *
	 * @param array $pass  Compile pass.
	 * @param mixed $index Control index (anything but an int maps none).
	 * @param mixed $role  Destination role.
	 * @return array<int,array<string,mixed>>
	 * @phpstan-param Surface_Pass $pass
	 */
	private static function destinations_for( array $pass, mixed $index, mixed $role ): array {
		if ( ! is_int( $index ) ) {
			return array();
		}
		return array_filter( $pass['presentation_targets'][ $index ]['destinations'] ?? array(), static fn( array $destination ): bool => $role === $destination['role'] );
	}

	/**
	 * Compile presentation destinations into the pass.
	 *
	 * @param array                          $pass         Compile pass.
	 * @param array<int,array<string,mixed>> $destinations Destinations.
	 * @param array<string,mixed>            $styles       Resolved styles.
	 * @param int                            $index        Control index.
	 * @param string                         $role         Destination role.
	 * @param array<string,mixed>|null       $condition    Variant condition.
	 * @param bool                           $emit_resets  Whether base resets are emitted.
	 * @phpstan-param Surface_Pass $pass
	 */
	private static function present( array &$pass, array $destinations, array $styles, int $index, string $role, ?array $condition, bool $emit_resets = true ): void {
		$grow = self::flex_grow( $styles );
		if ( 'control' === $role && null === $condition ) {
			$pass['control_flex_grow'][ $index ] = $grow ?? 0.0;
			// A capped control stops short of its share, so its wrapper keeps its size.
			$pass['control_flex_item'][ $index ] = isset( $styles['flex'] ) && in_array( $styles['max_width'] ?? 'none', array( 'none', '100%' ), true );
		}
		$grow ??= 'control' === $role ? ( $pass['control_flex_grow'][ $index ] ?? 0.0 ) : 0.0;
		if ( 'control' === $role && isset( $styles['width'] ) && ( $grow > 0 || ( $pass['control_flex_grow'][ $index ] ?? 0.0 ) > 0 || ! empty( $pass['control_flex_item'][ $index ] ) ) ) {
			$destinations = self::with_wrapper_item_width( $destinations, (string) $styles['width'] );
		}
		self::compile_presentation_destinations( $destinations, $styles, $index, $role, $condition, $pass['declared']['prefix'], $pass['rules'], $pass['operations'], $pass['losses'], $emit_resets, $grow );
	}

	/**
	 * A flex item control's percentage width is its share of the source row. The
	 * provider field wrapper is the row's item, so the wrapper takes that
	 * width and the control fills the wrapper. Against the wrapper, a small
	 * share (`flex: 1 1 auto; width: 1%`) would collapse the control to its
	 * padding, and a full one (`width: 100%`) only the wrapper's own content. Any other width stays on the control, with an auto wrapper.
	 *
	 * @param array<int,array<string,mixed>> $destinations Control destinations.
	 * @param string                         $width        Authored width.
	 * @return array<int,array<string,mixed>>
	 */
	private static function with_wrapper_item_width( array $destinations, string $width ): array {
		$wrapper = null;
		foreach ( $destinations as $key => $destination ) {
			if ( 'auto' === ( $destination['resets']['width'] ?? null ) && in_array( 'flex', $destination['properties'], true ) ) {
				$wrapper = $key;
			}
		}
		if ( null === $wrapper ) {
			return $destinations;
		}
		$share = str_contains( $width, '%' );
		foreach ( $destinations as $key => $destination ) {
			if ( $key === $wrapper ) {
				$destinations[ $key ]['properties'][] = 'width';
				$destinations[ $key ]['width']        = $share ? $width : 'auto';
			} elseif ( $share && in_array( 'width', $destination['properties'], true ) ) {
				$destinations[ $key ]['width'] = '100%';
			}
		}
		return $destinations;
	}

	/** The flex grow factor styles state, or null when they leave it to the cascade. */
	private static function flex_grow( array $styles ): ?float {
		if ( isset( $styles['flex_grow'] ) && is_numeric( $styles['flex_grow'] ) ) {
			return (float) $styles['flex_grow'];
		}
		if ( ! is_string( $styles['flex'] ?? null ) ) {
			return null;
		}
		return preg_match( '/^([0-9]+(?:\.[0-9]+)?)(?:\s|$)/', $styles['flex'], $flex ) ? (float) $flex[1] : 0.0;
	}

	/**
	 * Present each control container's base styles, with its surface chrome.
	 *
	 * @param array               $pass               Compile pass.
	 * @param array<string,mixed> $presentation_graph Validated presentation graph.
	 * @phpstan-param Surface_Pass $pass
	 */
	private static function compile_control_containers( array &$pass, array $presentation_graph ): void {
		foreach ( $presentation_graph['control_containers'] ?? array() as $control_container ) {
			$index        = $control_container['index'] ?? null;
			$destinations = self::destinations_for( $pass, $index, 'control_container' );
			if ( ! is_int( $index ) || empty( $destinations ) || ! is_array( $control_container['styles'] ?? null ) ) {
				$pass['losses'][] = self::presentation_loss( 'control_container_unsupported', is_int( $index ) ? $index : 0, 'control_container' );
				continue;
			}
			$styles = self::resolve_presentation_cascade( $control_container['styles'], $control_container['provenance'] ?? array() );
			self::present( $pass, $destinations, $styles, $index, 'control_container', null );
			foreach ( $destinations as $destination ) {
				self::control_container_chrome( $pass['declared'], $destination, $control_container['styles'], $index, null, $pass['chrome'], $pass['losses'] );
			}
		}
	}

	/**
	 * Present each control's base control, label, and required-marker styles.
	 *
	 * @param array               $pass               Compile pass.
	 * @param array<string,mixed> $presentation_graph Validated presentation graph.
	 * @return array<string,true> "index\nrole" keys that received a base pass.
	 * @phpstan-param Surface_Pass $pass
	 */
	private static function compile_controls( array &$pass, array $presentation_graph ): array {
		$base_presented = array();
		foreach ( $presentation_graph['controls'] ?? array() as $control ) {
			if ( ! is_array( $control ) || ! is_int( $control['index'] ?? null ) ) {
				continue;
			}
			foreach ( array( 'control', 'control_box', 'label', 'group_caption', 'required_marker' ) as $role ) {
				if ( ! isset( $control[ $role ]['styles'] ) || ! is_array( $control[ $role ]['styles'] ) ) {
					continue;
				}
				$destinations = self::destinations_for( $pass, $control['index'], $role );
				if ( empty( $destinations ) ) {
					$pass['losses'][] = self::presentation_loss( 'provider_structure_mismatch', $control['index'], $role );
					continue;
				}
				$styles = self::resolve_presentation_cascade( $control[ $role ]['styles'], $control[ $role ]['provenance'] ?? array() );
				self::present( $pass, $destinations, $styles, $control['index'], $role, null );
				$base_presented[ $control['index'] . "\n" . $role ] = true;
			}
		}
		return $base_presented;
	}

	/**
	 * Emit provider-default resets for destinations that only responsive variants style.
	 *
	 * A responsive capture can scope every presentation fact to a media query,
	 * leaving a destination with no unconditional pass. Its provider-default
	 * resets still belong outside every query, ahead of the conditional patches
	 * that may override them, exactly as they would beside a base style set.
	 *
	 * @param array               $pass               Compile pass.
	 * @param array<string,mixed> $presentation_graph Validated presentation graph.
	 * @param array<string,true>  $base_presented     "index\nrole" keys that received a base pass.
	 * @phpstan-param Surface_Pass $pass
	 */
	private static function compile_variant_resets( array &$pass, array $presentation_graph, array $base_presented ): void {
		foreach ( $presentation_graph['variants'] ?? array() as $variant ) {
			$index = $variant['index'] ?? null;
			$role  = $variant['role'] ?? null;
			if ( ! is_int( $index ) || ! in_array( $role, array( 'control', 'label', 'required_marker' ), true ) || isset( $base_presented[ $index . "\n" . $role ] ) ) {
				continue;
			}
			$base_presented[ $index . "\n" . $role ] = true;
			$destinations                            = array_filter( self::destinations_for( $pass, $index, $role ), static fn( array $destination ): bool => ! empty( $destination['resets'] ) );
			if ( ! empty( $destinations ) ) {
				self::present( $pass, $destinations, array(), $index, $role, null );
			}
		}
	}

	/**
	 * Present each responsive presentation patch, without repeating base resets.
	 *
	 * @param array               $pass               Compile pass.
	 * @param array<string,mixed> $presentation_graph Validated presentation graph.
	 * @phpstan-param Surface_Pass $pass
	 */
	private static function compile_presentation_variants( array &$pass, array $presentation_graph ): void {
		foreach ( $presentation_graph['variants'] ?? array() as $variant ) {
			$index = $variant['index'] ?? null;
			$role  = $variant['role'] ?? null;
			// Inline SVG parts are rendered by the companion's field-state projection.
			// They retain their source precedence in the validated v2 graph but have no
			// generic provider CSS destination here.
			if ( in_array( $role, array( 'visual_part', 'visual_group' ), true ) ) {
				continue;
			}
			// A producer can keep a stylesheet's implicit `media="all"` wrapper
			// (a device-split capture tags each device sheet that way). It holds at
			// every width, so its patch is unconditional rather than a lost variant.
			// It is still a patch: the base pass (or the reset pass above) already
			// released provider defaults, so it must not repeat those resets after
			// the base rule and undo the authored values there.
			$condition = self::canonical_condition( $variant['condition'] ?? null );
			$condition = self::is_media_all( $condition ) ? null : $condition;
			if ( 'control_container' === $role ) {
				$destinations = self::destinations_for( $pass, $index, 'control_container' );
				if ( ! is_int( $index ) || empty( $destinations ) || ( null !== $condition && ! self::safe_condition( $condition ) ) || ! is_array( $variant['style_patch'] ?? null ) ) {
					$pass['losses'][] = self::presentation_loss( 'control_container_unsupported', is_int( $index ) ? $index : 0, 'control_container' );
					continue;
				}
				// Together, as in the base pass: a fact one destination leaves to another is no loss.
				$styles = self::resolve_presentation_cascade( $variant['style_patch'], $variant['provenance'] ?? array(), $variant['precedence'] ?? array() );
				self::present( $pass, $destinations, $styles, $index, 'control_container', $condition, false );
				foreach ( $destinations as $destination ) {
					self::control_container_chrome( $pass['declared'], $destination, $variant['style_patch'], $index, $condition, $pass['chrome'], $pass['losses'] );
				}
				continue;
			}
			$destinations = self::destinations_for( $pass, $index, $role );
			if ( ! is_int( $index ) || ! in_array( $role, array( 'control', 'label', 'required_marker' ), true ) || empty( $destinations ) || ( null !== $condition && ! self::safe_condition( $condition ) ) || ! is_array( $variant['style_patch'] ?? null ) ) {
				$pass['losses'][] = self::presentation_loss( 'responsive_layout_ownership', is_int( $index ) ? $index : 0, is_string( $role ) ? $role : 'control' );
				continue;
			}
			$styles = self::resolve_presentation_cascade( $variant['style_patch'], $variant['provenance'] ?? array(), $variant['precedence'] ?? array() );
			self::present( $pass, $destinations, $styles, $index, $role, $condition, false );
		}
	}

	/**
	 * Look up a declared surface.
	 *
	 * @param string $name Surface name.
	 * @return Surface
	 * @throws InvalidArgumentException When the surface is not declared.
	 */
	/** Trusted grammar additions for a provider's rendered surfaces. */
	private static function grammar(): array {
		$grammar = Static_Site_Importer_Entity_Materializer_Registry::operation( 'form_overlay_grammar' );
		return null !== $grammar ? $grammar( array() ) : array();
	}

	/**
	 * Find the surface and apply registered provider DOM settings.
	 *
	 * @param string $name Surface name.
	 * @return Surface
	 */
	private static function surface( string $name ): array {
		if ( ! isset( self::SURFACES[ $name ] ) ) {
			// ssi-error-class: programmer
			throw new InvalidArgumentException( 'Unknown provider layout overlay surface.' );
		}
		return Static_Site_Importer_Entity_Materializer_Registry::filter( 'form_overlay_surface', self::SURFACES[ $name ], $name );
	}

	/**
	 * Address a selector (or a two-part selector list) inside a surface.
	 *
	 * @param string $prefix   Surface selector prefix.
	 * @param string $selector Scoped selector.
	 */
	private static function surface_selector( string $prefix, string $selector ): string {
		if ( '' === $prefix ) {
			return $selector;
		}
		return implode( ', ', array_map( static fn( string $part ): string => 1 === preg_match( '/^\.' . self::SCOPE . '(?![a-z0-9_-])/', $part ) ? $prefix . $part : $part, explode( ', ', $selector ) ) );
	}

	/**
	 * Emit one control container's authored declarations, unreset, at its prefixed
	 * destination on a chrome surface.
	 *
	 * Every pass validates these declarations, so each records their losses once
	 * more (the receipt contract); only a surface that declares chrome emits it.
	 *
	 * @param array                    $declared    Declared surface (see SURFACES).
	 * @param array<string,mixed>      $destination Control-container destination.
	 * @param array<string,mixed>      $styles      Authored styles.
	 * @param int                      $index       Control index.
	 * @param array<string,mixed>|null $condition   Variant condition.
	 * @param array<int,string>        $chrome      Chrome rules, appended to.
	 * @param array<mixed>             $losses      Losses, appended to.
	 * @phpstan-param Surface $declared
	 */
	private static function control_container_chrome( array $declared, array $destination, array $styles, int $index, ?array $condition, array &$chrome, array &$losses ): void {
		$declarations = self::presentation_declarations( $styles, $index, 'control_container', $losses, $destination['properties'] );
		if ( ! $declared['control_container_chrome'] || empty( $declarations ) ) {
			return;
		}
		$rule     = self::surface_selector( $declared['prefix'], self::authoritative_presentation_selector( $destination['selector'] ) ) . '{' . implode( ';', $declarations ) . '}';
		$chrome[] = null === $condition ? $rule : self::conditional_rule( $condition, $rule );
	}

	/**
	 * Append rules to a compiled overlay, which may be empty when the
	 * source form had no presentation to compile. The result is re-assembled
	 * through the canonical artifact header and overlay builder.
	 *
	 * @param array<string,mixed> $overlay Compiled overlay, or an empty array.
	 * @param array<int,string>   $rules   Rules in the compiled grammar, prefixed for their surface.
	 * @param string              $surface A declared surface name (see SURFACES).
	 * @return array<string,mixed>
	 */
	public static function with_rules( array $overlay, array $rules, string $surface = self::SURFACE_FRONT_END ): array {
		$sheets   = array(
			'css'        => self::artifact( $overlay, 'css' ),
			'editor_css' => self::artifact( $overlay, 'editor_css' ),
		);
		$sheet    = self::SURFACES[ $surface ]['css'];
		$css      = $sheets[ $sheet['key'] ];
		$existing = '' === $css ? array() : array_slice( explode( "\n", rtrim( $css, "\n" ) ), 1 );
		$rules    = array_merge( $existing, $rules );

		$sheets[ $sheet['key'] ] = '/* Static Site Importer ' . $sheet['label'] . ': ' . substr( hash( 'sha256', implode( "\n", $rules ) ), 0, 12 ) . " */\n" . implode( "\n", $rules ) . "\n";
		return self::overlay(
			array(
				'css'                => $sheets['css'],
				'editor_css'         => $sheets['editor_css'],
				'context_css'        => self::artifact( $overlay, 'context_css' ),
				'editor_context_css' => self::artifact( $overlay, 'editor_context_css' ),
			)
		);
	}

	/**
	 * Lay each painted control frame out in the editor, where the provider's
	 * field keeps its caption inside the frame.
	 *
	 * The front end moves the frame around the rendered control. The editor
	 * cannot move a block, so the frame becomes a grid with the caption in its
	 * first row and the control with its decoration in its second. The frame
	 * itself paints nothing: its `::before` fills the second row and takes the
	 * frame's paint (Form_Readable_Substitution::with_control_frame_destinations()).
	 *
	 * @param array<string,mixed>                                                             $overlay Compiled overlay.
	 * @param string                                                                          $scope   Provider form scope.
	 * @param array<int,array{hook:string,control:string,before:int,after:int,height:string}> $frames  Editor frames.
	 * @return array<string,mixed>
	 */
	public static function with_control_frames( array $overlay, string $scope, array $frames ): array {
		$css = self::artifact( $overlay, 'editor_css' );
		if ( array() === $frames || '' === $css ) {
			return $overlay;
		}
		$rules = array_slice( explode( "\n", rtrim( $css, "\n" ) ), 1 );
		foreach ( $frames as $frame ) {
			$rules = array_merge( $rules, self::control_frame_rules( $scope, $frame['hook'], $frame['control'], $frame['before'], $frame['after'], $frame['height'] ) );
		}
		$framed = '/* Static Site Importer ' . self::SURFACES[ self::SURFACE_EDITOR ]['css']['label'] . ': ' . substr( hash( 'sha256', implode( "\n", $rules ) ), 0, 12 ) . " */\n" . implode( "\n", $rules ) . "\n";
		if ( strlen( $framed ) + strlen( self::artifact( $overlay, 'editor_context_css' ) ) > self::overlay_byte_limit( $framed ) ) {
			// Without its layout the frame keeps its own source paint, around the caption too.
			return $overlay;
		}
		return self::overlay(
			array(
				'css'                => self::artifact( $overlay, 'css' ),
				'editor_css'         => $framed,
				'context_css'        => self::artifact( $overlay, 'context_css' ),
				'editor_context_css' => self::artifact( $overlay, 'editor_context_css' ),
			)
		);
	}

	/**
	 * The editor rules of one painted control frame.
	 *
	 * @return array<int,string>
	 */
	private static function control_frame_rules( string $scope, string $hook, string $control, int $before, int $after, string $height ): array {
		$frame   = self::SURFACES[ self::SURFACE_EDITOR ]['prefix'] . '.' . $scope . '.' . $scope . ' .' . $hook;
		$columns = str_repeat( 'auto ', $before ) . 'minmax(0,1fr)' . str_repeat( ' auto', $after );
		$row     = '' === $height ? 'auto' : 'minmax(' . $height . ',auto)';
		return array(
			$frame . '{display:grid!important;grid-template-columns:' . $columns . '!important;grid-template-rows:auto ' . $row . '!important;row-gap:0!important;height:auto!important;min-height:0!important;position:relative!important;isolation:isolate!important;border-color:transparent!important;background:none!important}',
			$frame . '::before{content:"";position:absolute;inset:0;grid-row:2;z-index:-1;box-sizing:border-box;pointer-events:none}',
			$frame . ' > *{grid-row:2}',
			// Every block between the frame and the control spans both rows, so
			// the caption and the control inside the field reach the frame's rows.
			$frame . ' :has(.' . $control . '){display:grid!important;grid-row:1 / 3!important;grid-template-rows:subgrid!important;grid-template-columns:minmax(0,1fr)!important;row-gap:0!important;align-self:stretch!important}',
			$frame . ' > :has(.' . $control . '){grid-column:' . ( $before + 1 ) . '!important}',
			$frame . ' .' . $control . '{grid-row:2;align-self:center}',
		);
	}

	/** Whether a rule is one `control_frame_rules()` writes. */
	private static function safe_control_frame_rule( string $rule ): bool {
		$hook = '(?<hook>' . self::NODE . '-destination-frame)';
		if ( 1 !== preg_match( '/^' . preg_quote( self::SURFACES[ self::SURFACE_EDITOR ]['prefix'], '/' ) . '\.(?<scope>' . self::SCOPE . ')\.\k<scope> \.' . $hook . '(?=[ :{])/', $rule, $frame ) ) {
			return false;
		}
		preg_match( '/^[^{]* (?:> )?(?::has\()?\.(' . self::NODE . '(?:-destination-[a-z]+)?)\)?\{/', substr( $rule, strlen( $frame[0] ) ), $control );
		preg_match( '/grid-template-columns:((?:auto ){0,8})minmax\(0,1fr\)((?: auto){0,8})!important;grid-template-rows:auto (?:auto|minmax\(([0-9.]{1,9}(?:px|rem|em)),auto\))!/', $rule, $tracks );
		preg_match( '/\{grid-column:([1-9])!important\}$/D', $rule, $column );
		$before = isset( $column[1] ) ? (int) $column[1] - 1 : substr_count( $tracks[1] ?? '', 'auto' );
		return in_array( $rule, self::control_frame_rules( $frame['scope'], $frame['hook'], $control[1] ?? '', $before, substr_count( $tracks[2] ?? '', 'auto' ), $tracks[3] ?? '' ), true );
	}

	/**
	 * Assemble compiled artifacts into the canonical overlay with its integrity fields.
	 *
	 * @param array<string,string> $artifacts Artifact key (`css`, `editor_css`, `context_css`, `editor_context_css`) => compiled CSS.
	 * @return array<string,mixed>
	 */
	private static function overlay( array $artifacts ): array {
		if ( '' === implode( '', $artifacts ) ) {
			return array();
		}
		$css        = $artifacts['css'] ?? '';
		$editor_css = $artifacts['editor_css'] ?? '';
		$overlay    = array(
			'schema'        => self::OVERLAY_SCHEMA,
			'css'           => $css,
			'editor_css'    => $editor_css,
			'sha256'        => hash( 'sha256', $css ),
			'bytes'         => strlen( $css ),
			'editor_sha256' => hash( 'sha256', $editor_css ),
			'editor_bytes'  => strlen( $editor_css ),
		);
		foreach ( array( 'context', 'editor_context' ) as $key ) {
			$value = $artifacts[ $key . '_css' ] ?? '';
			if ( '' !== $value ) {
				$overlay[ $key . '_css' ]    = $value;
				$overlay[ $key . '_sha256' ] = hash( 'sha256', $value );
				$overlay[ $key . '_bytes' ]  = strlen( $value );
			}
		}
		return $overlay;
	}

	/**
	 * Read one compiled artifact from an overlay.
	 *
	 * @param array<string,mixed> $overlay Overlay.
	 * @param string              $key     Artifact key.
	 */
	private static function artifact( array $overlay, string $key ): string {
		$value = $overlay[ $key ] ?? '';
		return is_string( $value ) ? $value : '';
	}

	/**
	 * A compile that degrades to one recorded structure loss.
	 *
	 * @param string $error Map or bound error.
	 * @return array{overlay:array<string,mixed>,css:string,operations:array<int,array<string,mixed>>,losses:array<int,array<string,mixed>>}
	 */
	private static function failed_compile( string $error ): array {
		return array(
			'overlay'    => array(),
			'css'        => '',
			'operations' => array(),
			'losses'     => array(
				array(
					'dimension'   => 'layout',
					'reason_code' => 'provider_structure_mismatch',
					'map_error'   => $error,
				),
			),
		);
	}

	/**
	 * Merge equivalent rules only across intervening rules that provably cannot
	 * compete: disjoint mapped nodes, distinct subject elements, or declarations
	 * in disjoint property families.
	 *
	 * @param string[] $rules Compiled rules in cascade order.
	 * @return string[]
	 */
	private static function compact_rules( array $rules ): array {
		$compacted = array();
		$previous  = null;
		$parsed    = array();
		foreach ( $rules as $rule ) {
			$parts = self::compaction_rule_parts( $rule );
			if ( null === $parts ) {
				$compacted[] = $rule;
				$previous    = null;
				$parsed[]    = null;
				continue;
			}
			// Move this selector left only while every intervening rule is disjoint.
			// Unknown selectors, shared nodes, shorthands and at-rule interactions
			// are barriers; no property-independence assumption is needed.
			$merged = false;
			for ( $index = count( $parsed ) - 1; $index >= 0; --$index ) {
				$candidate = $parsed[ $index ];
				if ( null === $candidate ) {
					break;
				}
				if ( $candidate[1] === $parts[1] && $candidate[3] === $parts[3] && $candidate[4] === $parts[4] && substr_count( $candidate[2] . ', ' . $parts[2], ', ' ) < 128 ) {
					$candidate[2]        = self::selector_union( $candidate[2], $parts[2] );
					$parsed[ $index ]    = $candidate;
					$compacted[ $index ] = $candidate[1] . $candidate[2] . '{' . $candidate[3] . '}' . $candidate[4];
					$previous            = end( $parsed );
					$merged              = true;
					break;
				}
				if ( ! self::disjoint_node_selectors( $parts[2], $candidate[2] ) && ! self::disjoint_subject_elements( $parts[2], $candidate[2] ) && ! self::disjoint_declarations( $parts[3], $candidate[3] ) ) {
					break;
				}
			}
			if ( $merged ) {
				continue;
			}
			if ( null !== $previous && $previous[3] === $parts[3] ) {
				if ( $previous[1] === $parts[1] && $previous[4] === $parts[4] && substr_count( $previous[2] . ', ' . $parts[2], ', ' ) < 128 ) {
					$previous[2] = self::selector_union( $previous[2], $parts[2] );
				} elseif ( $previous[2] === $parts[2] && '}' === $previous[4] && '}' === $parts[4] && str_starts_with( $previous[1], '@media ' ) && str_starts_with( $parts[1], '@media ' ) ) {
					$queries  = CssValueSplitter::splitTopLevel( substr( $previous[1], 7, -1 ) . ',' . substr( $parts[1], 7, -1 ), array( ',' ) );
					$previous = count( $queries ) <= 128 ? $previous : null;
					if ( null !== $previous ) {
						$previous[1] = '@media ' . implode( ',', $queries ) . '{';
					}
				} else {
					$previous = null;
				}
				if ( null !== $previous ) {
					$parsed[ count( $parsed ) - 1 ]       = $previous;
					$compacted[ count( $compacted ) - 1 ] = $previous[1] . $previous[2] . '{' . $previous[3] . '}' . $previous[4];
					continue;
				}
			}
			$compacted[] = $rule;
			$previous    = $parts;
			$parsed[]    = $parts;
		}
		return $compacted;
	}

	/**
	 * Two selector lists as one, each selector named once.
	 *
	 * @param string $left  First selector list.
	 * @param string $right Second selector list.
	 */
	private static function selector_union( string $left, string $right ): string {
		return implode( ', ', array_unique( array_merge( explode( ', ', $left ), explode( ', ', $right ) ) ) );
	}

	/**
	 * Read one compiled rule, optionally inside single-child condition blocks.
	 * Anything else stays opaque to the cascade compactor.
	 *
	 * @param string $css Compiled rule.
	 * @return array{1:string,2:string,3:string,4:string}|null
	 */
	private static function compaction_rule_parts( string $css ): ?array {
		$tree = new CssRuleTree( $css );
		if ( ! $tree->wellFormed ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Blocks Engine API.
			return null;
		}
		$scope = -1;
		$end   = strlen( $css ) - 1;
		while ( true ) {
			$rules = iterator_to_array( $tree->rules( $scope ), false );
			if ( 1 !== count( $rules ) || $rules[0]['end'] !== $end || $rules[0]['start'] !== $scope + 1 ) {
				return null;
			}
			$boundary = $rules[0]['boundary'];
			$prelude  = substr( $css, $scope + 1, $boundary - $scope - 1 );
			if ( '{' !== $css[ $boundary ] || '' === $prelude ) {
				return null;
			}
			if ( str_starts_with( $prelude, '@media ' ) || str_starts_with( $prelude, '@container ' ) ) {
				$scope = $boundary;
				--$end;
				continue;
			}
			$body = substr( $css, $boundary + 1, $end - $boundary - 1 );
			if ( str_starts_with( $prelude, '@' ) || strpbrk( $body, '{}' ) !== false ) {
				return null;
			}
			return array(
				1 => substr( $css, 0, $scope + 1 ),
				2 => $prelude,
				3 => $body,
				4 => substr( $css, $end + 1 ),
			);
		}
	}

	/**
	 * Only simple, per-node boxes prove that two selector lists cannot compete.
	 * A node's core/button link is its own box too: only that node's wrapper
	 * holds it, so distinct nodes' links never share an element. A node's
	 * placeholder belongs to that node's own control in the same way, and a choice
	 * option holds only its own input, whose state it can also show. Labels
	 * reached as `> label` are unclassed provider markup (the editor RichText or
	 * a choice option label) under the node that carries the label class, and
	 * the provider's required marker is likewise an unclassed span. A dropdown's
	 * `select` and its icon sit inside that dropdown's control.
	 *
	 * @param string $left  First selector list.
	 * @param string $right Second selector list.
	 * @return bool
	 */
	private static function disjoint_node_selectors( string $left, string $right ): bool {
		$nodes = array();
		foreach ( array( $left, $right ) as $selectors ) {
			$group = array();
			foreach ( explode( ', ', $selectors ) as $selector ) {
				if ( ! preg_match( self::grammar()['node_selector'] ?? '/^\.' . self::SCOPE . ' \.(' . self::NODE . ')$/D', $selector, $match ) ) {
					return false;
				}
				$group[] = $match[1];
			}
			$nodes[] = $group;
		}
		return ! array_intersect( $nodes[0], $nodes[1] );
	}

	/**
	 * Selectors whose subjects name different element types never match one element.
	 * The provider's editor option block is known markup too: the block `div` carrying
	 * the choice-label marker holds the native checkbox and a label wrapper with the
	 * label RichText `div` and the required `span`, so those roles never share an
	 * element even where their tags agree.
	 *
	 * @param string $left  First selector list.
	 * @param string $right Second selector list.
	 * @return bool
	 */
	private static function disjoint_subject_elements( string $left, string $right ): bool {
		$subjects = array();
		foreach ( array( $left, $right ) as $selectors ) {
			$group = array();
			foreach ( explode( ', ', $selectors ) as $selector ) {
				$subject = self::subject_element( $selector );
				if ( null === $subject ) {
					return false;
				}
				$group[] = $subject;
			}
			$subjects[] = $group;
		}
		foreach ( $subjects[0] as $one ) {
			foreach ( $subjects[1] as $other ) {
				if ( $one[0] === $other[0] && ( null === $one[1] || null === $other[1] || $one[1] === $other[1] ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * The subject's element type, and its role in known provider markup if any.
	 *
	 * @param string $selector One complex selector.
	 * @return array{0:string,1:?string}|null
	 */
	private static function subject_element( string $selector ): ?array {
		foreach ( array(
			...( self::grammar()['subject_roles'] ?? array() ),
		) as $pattern => $subject ) {
			if ( preg_match( $pattern, $selector ) ) {
				return $subject;
			}
		}
		return preg_match( '/(?:^|[ >+~])([a-z][a-z0-9]*)(?:[.#][a-zA-Z0-9_-]+)*$/D', $selector, $match ) ? array( $match[1], null ) : null;
	}

	/**
	 * Rules that set no common property family cannot override each other, so
	 * their relative order never changes the cascade. Families are deliberately
	 * coarse: shorthands, longhands, logical and physical forms share one.
	 *
	 * @param string $left  First declaration block.
	 * @param string $right Second declaration block.
	 * @return bool
	 */
	private static function disjoint_declarations( string $left, string $right ): bool {
		$families = array();
		foreach ( array( $left, $right ) as $declarations ) {
			$group = array();
			foreach ( explode( ';', $declarations ) as $declaration ) {
				if ( '' === trim( $declaration ) ) {
					continue;
				}
				if ( ! preg_match( '/^\s*(-[a-z]+-)?([a-z][a-z0-9-]*)\s*:/D', $declaration, $match ) ) {
					return false;
				}
				$family  = strtok( $match[2], '-' );
				$group[] = self::PROPERTY_FAMILY_ALIASES[ $family ] ?? $family;
			}
			$families[] = $group;
		}
		return ! in_array( 'all', array_merge( ...$families ), true ) && ! array_intersect( $families[0], $families[1] );
	}

	/**
	 * Budget follows mapped node hooks, not selector repetitions or supplied metadata.
	 * The same calculation admits front-end and editor artifacts, including context.
	 * Base 16 KiB + 1 KiB per unique mapped node, capped at 64 KiB per surface.
	 *
	 * @param string $css Compiled surface CSS.
	 * @return int
	 */
	private static function overlay_byte_limit( string $css ): int {
		preg_match_all( '/\.' . self::NODE . '(?![a-z0-9_])/', $css, $nodes );
		return min( self::MAX_OVERLAY_BYTES, self::BASE_OVERLAY_BYTES + count( array_unique( $nodes[0] ) ) * self::BYTES_PER_MAPPED_NODE );
	}

	/** CSS properties a form context rule may declare, keyed by fact name. */

	/** Validate a compiler-produced overlay before it is admitted to a stylesheet. */
	public static function validate_overlay( mixed $overlay ): ?array {
		$schema     = is_array( $overlay ) && is_string( $overlay['schema'] ?? null ) ? $overlay['schema'] : '';
		$validators = function_exists( 'apply_filters' ) ? apply_filters( 'static_site_importer_presentation_validators', array() ) : array();
		$validate   = $validators[ $schema ] ?? null;
		if ( is_callable( $validate ) ) {
			return $validate( $overlay );
		}
		if ( ! is_array( $overlay ) ) {
			return null;
		}
		$expected_keys = isset( $overlay['editor_css'] ) ? array( 'schema', 'css', 'editor_css', 'sha256', 'bytes', 'editor_sha256', 'editor_bytes' ) : array( 'schema', 'css', 'sha256', 'bytes' );
		foreach ( array( array( 'context_css', 'context_sha256', 'context_bytes' ), array( 'editor_context_css', 'editor_context_sha256', 'editor_context_bytes' ) ) as $optional_keys ) {
			if ( isset( $overlay[ $optional_keys[0] ] ) ) {
				if ( ! is_string( $overlay[ $optional_keys[0] ] ) || ! is_string( $overlay[ $optional_keys[1] ] ?? null ) || ! is_int( $overlay[ $optional_keys[2] ] ?? null ) ) {
					return null;
				}
				$expected_keys = array_merge( $expected_keys, $optional_keys );
			}
		}
		if ( array_keys( $overlay ) !== $expected_keys || self::OVERLAY_SCHEMA !== ( $overlay['schema'] ?? null ) || ! is_string( $overlay['css'] ?? null ) || ( isset( $overlay['editor_css'] ) && ( ! is_string( $overlay['editor_css'] ) || ! is_string( $overlay['editor_sha256'] ?? null ) || ! is_int( $overlay['editor_bytes'] ?? null ) ) ) || ! is_string( $overlay['sha256'] ?? null ) || ! is_int( $overlay['bytes'] ?? null ) ) {
			return null;
		}
		// Integrity of each artifact, in order: `css`, `editor_css`, `context_css`,
		// `editor_context_css`. The front-end `css` is checked even when empty.
		foreach ( array( 'css', 'context' ) as $role ) {
			foreach ( array( self::SURFACE_FRONT_END, self::SURFACE_EDITOR ) as $surface ) {
				$key   = self::SURFACES[ $surface ][ $role ]['key'];
				$value = $overlay[ $key ] ?? '';
				if ( 'css' !== $key && '' === $value ) {
					continue;
				}
				$field  = substr( $key, 0, -strlen( 'css' ) );
				$sha256 = $overlay[ $field . 'sha256' ];
				$bytes  = $overlay[ $field . 'bytes' ];
				if ( strlen( $value ) !== $bytes || $bytes > self::MAX_OVERLAY_BYTES || ! preg_match( '/^[a-f0-9]{64}$/D', $sha256 ) || ! hash_equals( $sha256, hash( 'sha256', $value ) ) ) {
					return null;
				}
			}
		}
		$css                = $overlay['css'];
		$editor_css         = $overlay['editor_css'] ?? '';
		$context_css        = $overlay['context_css'] ?? '';
		$editor_context_css = $overlay['editor_context_css'] ?? '';
		if ( strlen( $css ) + strlen( $context_css ) > self::overlay_byte_limit( $css ) || strlen( $editor_css ) + strlen( $editor_context_css ) > self::overlay_byte_limit( $editor_css ) ) {
			return null;
		}
		if ( '' === $css && '' === $editor_css && '' === $context_css && '' === $editor_context_css ) {
			return null;
		}
		foreach ( array( self::SURFACE_FRONT_END, self::SURFACE_EDITOR ) as $surface ) {
			foreach ( array( self::SURFACES[ $surface ]['css'], self::SURFACES[ $surface ]['context'] ) as $artifact ) {
				$value = self::artifact( $overlay, $artifact['key'] );
				if ( '' !== $value && ! self::safe_compiled_artifact( $value, $artifact['label'], $artifact['rule'] ) ) {
					return null;
				}
			}
		}
		return $overlay;
	}

	/**
	 * Admit one compiled artifact: its declared header, then every rule in its declared grammar.
	 *
	 * @param string $css     Compiled artifact.
	 * @param string $label   Declared header label.
	 * @param string $grammar Declared rule grammar: `compiled`, `editor` or `context`.
	 */
	private static function safe_compiled_artifact( string $css, string $label, string $grammar ): bool {
		if ( ! preg_match( '/^\/\* Static Site Importer ' . preg_quote( $label, '/' ) . ': [a-f0-9]{12} \*\/\n/', $css, $header ) ) {
			return false;
		}
		$body = substr( $css, strlen( $header[0] ) );
		// The one admitted url() is an inline SVG glyph: a choice proxy's image or a phone trigger icon's mask.
		$unglyphed = preg_replace( '/(background|mask)-image:' . self::GLYPH_IMAGE . '(?=[;}!])/', '$1-image:none', $body ) ?? $body;
		if ( ! str_ends_with( $body, "\n" ) || str_contains( $unglyphed, 'url(' ) || str_contains( $body, '@import' ) ) {
			return false;
		}
		foreach ( array_filter( explode( "\n", trim( $body ) ) ) as $rule ) {
			$safe = match ( $grammar ) {
				'context' => self::safe_context_fallback_artifact_rule( $rule ),
				'editor'  => self::safe_editor_compiled_rule( $rule ),
				default   => self::safe_compiled_rule( $rule ),
			};
			if ( ! $safe ) {
				return false;
			}
		}
		return true;
	}

	/** The body of an admitted `@media` / `@container` rule, or null when the rule is not one. */
	private static function unwrap_condition( string $rule ): ?string {
		if ( preg_match( '/^@(?:media (?<query>' . self::MEDIA_FEATURE_QUERY . ')(?:,(?&query)){0,127}|container (?&query))\{(?<body>.+)\}$/D', $rule, $matches ) ) {
			return $matches['body'];
		}
		return null;
	}

	private static function safe_context_fallback_artifact_rule( string $rule ): bool {
		$body = self::unwrap_condition( $rule );
		if ( null !== $body ) {
			return self::safe_context_fallback_artifact_rule( $body );
		}
		return self::safe_context_fallback_rule( $rule );
	}

	private static function safe_editor_compiled_rule( string $rule ): bool {
		$body = self::unwrap_condition( $rule );
		if ( null !== $body ) {
			return self::safe_editor_compiled_rule( $body );
		}
		if ( self::safe_control_frame_rule( $rule ) ) {
			return true;
		}
		$prefix = self::SURFACES[ self::SURFACE_EDITOR ]['prefix'];
		if ( ! preg_match( '/^([^{}]+)\{([^{}]+)\}$/D', $rule, $matches ) ) {
			return false;
		}
		$selectors = explode( ', ', $matches[1] );
		return count( $selectors ) <= 128 && ! array_filter( $selectors, static fn( string $selector ): bool => ! str_starts_with( $selector, $prefix ) || ! self::safe_compiled_rule( substr( $selector, strlen( $prefix ) ) . '{' . $matches[2] . '}' ) );
	}

	private static function safe_compiled_rule( string $rule ): bool {
		if ( preg_match( '/^([^{}]+)\{([^{}]+)\}$/D', $rule, $list ) && str_contains( $list[1], ', ' ) ) {
			$selectors = explode( ', ', $list[1] );
			return count( $selectors ) <= 128 && ! array_filter( $selectors, static fn( string $selector ): bool => ! self::safe_compiled_rule( $selector . '{' . $list[2] . '}' ) );
		}
		$grammar = self::grammar();
		$suffix  = self::surface( self::SURFACE_EDITOR )['field_control']['suffix'] ?? '';
		if ( '' !== $suffix ) {
			$rule = str_replace( $suffix . '{', '{', $rule );
		}
		if ( self::safe_context_fallback_rule( $rule ) ) {
			return true;
		}
		if ( preg_match( '/^(\.' . self::SCOPE . '(?:\.' . self::SCOPE . ')? \.' . self::NODE . ')::placeholder\{color:revert-layer;opacity:revert-layer\}$/D', $rule ) ) {
			return true;
		}
		// Admit only the scoped label-weight reset, not arbitrary label styling.
		if ( isset( $grammar['label_reset'] ) && preg_match( $grammar['label_reset'], $rule ) ) {
			return true;
		}
		foreach ( array( 'form_body_flow', 'form_fill', 'text_reset', 'select_reset' ) as $form_rule ) {
			if ( isset( $grammar[ $form_rule ] ) && preg_match( $grammar[ $form_rule ], $rule ) ) {
				return true;
			}
		}
		// Provider dropdown chrome may only be suppressed within a generated
		// select hook. Do not admit arbitrary declarations on provider icons.
		if ( isset( $grammar['dropdown_reset'] ) && preg_match( $grammar['dropdown_reset'], $rule ) ) {
			return true;
		}
		if ( isset( $grammar['phone_country_icon'] ) && preg_match( $grammar['phone_country_icon'], $rule, $icon ) ) {
			return ! isset( $icon['image'] ) || ( self::safe_presentation_value( $icon['color'] ) && self::safe_glyph_image( $icon['image'] ) );
		}
		if ( isset( $grammar['confirmation'] ) && preg_match( $grammar['confirmation'], $rule, $sent ) ) {
			$values = array_filter( array_intersect_key( $sent, array_flip( array( 'color', 'family', 'size', 'phone' ) ) ) );
			return ! array_filter( $values, static fn( string $value ): bool => ! self::safe_presentation_value( $value ) );
		}
		$body = self::unwrap_condition( $rule );
		if ( null !== $body ) {
			return self::safe_compiled_rule( $body );
		}
		// The provider form target is admitted as both of its rendered spellings,
		// so a compiled rule may carry that two-part selector list.
		$scope_selector = $grammar['compiled_selector'] ?? '\.' . self::SCOPE . '(?:\.' . self::SCOPE . ')?' . self::PORTABLE_TARGET;
		if ( ! preg_match( '/^([^{}]+)\{([^{}]+)\}$/D', $rule, $matches ) ) {
			return false;
		}
		$native_safe = false;
		if ( preg_match( '/^(\.' . self::SCOPE . ')/', $matches[1], $scope_match ) ) {
			$scope       = $scope_match[1];
			$selector    = str_starts_with( $matches[1], $scope . $scope ) ? substr( $matches[1], strlen( $scope ) ) : $matches[1];
			$native_safe = ( str_contains( $selector, '.ssi-native-form-topology' ) && self::safe_selector( $selector, $scope ) )
				|| ( in_array( substr( $selector, strlen( $scope ) ), array_filter( array( ' .ssi-native-control-shell', ...( $grammar['native_passthrough'] ?? array() ), self::surface( self::SURFACE_FRONT_END )['container_passthrough'][0]['suffix'] ?? '' ) ), true ) && 'display:contents' === $matches[2] );
		}
		$unguarded_selector = preg_replace( '/:not\(:has\(\.' . self::NODE . '(?:-destination-[a-z][a-z0-9-]{0,31})?:not\((?::not\([^()]*\))+\)\)\)/', '', $matches[1] );
		$unguarded_selector = str_replace( array( ':not([style*="font"]):not(.has-custom-font-size):not([class*="-font-size"])', ':not([style*="padding"])', ':not([style*="letter-spacing"])', ':not([style*="text-transform"])', ':not([style*="radius"])', self::TEXT_COLOR_GUARD ), '', $unguarded_selector );
		// A painted control frame draws on the row of its own `::before` in the editor.
		$unguarded_selector = preg_replace( '/(-destination-frame)::before$/D', '$1', $unguarded_selector );
		if ( ! preg_match( '/^' . $scope_selector . '$/D', $unguarded_selector ) && ! $native_safe ) {
			return false;
		}
		$layout_allowed       = array( 'display', 'float', 'width', 'height', 'grid-template-columns', 'grid-template-rows', 'gap', 'row-gap', 'column-gap', 'flex-direction', 'flex-wrap', 'align-items', 'align-content', 'justify-content', 'align-self', 'justify-self', 'order', 'flex', 'flex-grow', 'flex-shrink', 'flex-basis', 'grid-column', 'grid-row', 'grid-area', 'margin-block-start', 'margin-block-end', 'margin-inline-start', 'margin-inline-end', 'position', 'z-index', 'pointer-events', ...array_values( self::box_property_map() ) );
		$presentation_allowed = array_merge( array_values( self::presentation_property_map() ), array( 'color', 'flex', 'font', 'box-shadow', 'outline', 'outline-offset', 'overflow' ) );
		foreach ( explode( ';', $matches[2] ) as $declaration ) {
			$declaration = preg_replace( '/!important$/D', '', $declaration ) ?? $declaration;
			if ( 'transform:none' === $declaration || 'word-break:normal' === $declaration ) {
				continue;
			}
			if ( preg_match( '/^(--[a-z][a-z0-9-]{0,79}):(.+)$/D', $declaration, $alias ) ) {
				if ( ! self::safe_presentation_value( $alias[2] ) ) {
					return false;
				}
				continue;
			}
			if ( ! preg_match( '/^([a-z-]+):(.+)$/D', $declaration, $parts ) || ( ! in_array( $parts[1], $layout_allowed, true ) && ! in_array( $parts[1], $presentation_allowed, true ) ) || ( in_array( $parts[1], $presentation_allowed, true ) ? ! ( self::safe_presentation_value( $parts[2] ) || ( 'background-image' === $parts[1] && self::safe_glyph_image( $parts[2] ) ) ) : ! self::safe_value( str_replace( array( 'grid-template-columns', 'grid-template-rows', 'flex-direction', 'flex-wrap', 'align-items', 'align-content', 'justify-content', 'align-self', 'justify-self', 'flex-grow', 'flex-shrink', 'flex-basis', 'grid-column', 'grid-row', 'grid-area' ), array( 'columns', 'rows', 'direction', 'wrap', 'align_items', 'align_content', 'justify_content', 'align_self', 'justify_self', 'flex_grow', 'flex_shrink', 'flex_basis', 'column', 'row', 'area' ), $parts[1] ), $parts[2] ) ) ) {
				return false;
			}
		}
		return true;
	}

	private static function context_property_map(): array {
		$keys = array( 'color', 'font_family', 'font_size', 'font_style', 'font_weight', 'letter_spacing', 'line_height', 'text_transform', 'text_align', 'margin', 'margin_top', 'margin_right', 'margin_bottom', 'margin_left', 'margin_block_start', 'margin_block_end', 'margin_inline_start', 'margin_inline_end', 'padding', 'padding_top', 'padding_right', 'padding_bottom', 'padding_left', 'padding_block_start', 'padding_block_end', 'padding_inline_start', 'padding_inline_end', 'min_height', 'grid_column', 'grid_row', 'grid_area', 'order', 'align_self', 'justify_self' );
		return array_combine( $keys, array_map( static fn( string $key ): string => str_replace( '_', '-', $key ), $keys ) );
	}

	private static function safe_context_fallback_rule( string $rule ): bool {
		if ( preg_match( '/^:where\((\.' . self::SCOPE . ')\) :where\(\.(ssi-context-[a-f0-9]{12})\)\.([A-Za-z_][A-Za-z0-9_-]{0,79})\{([^{}]+)\}$/D', $rule, $matches ) ) {
			$allowed = array( 'color', 'font-family', 'font-size', 'font-style', 'font-weight', 'letter-spacing', 'line-height', 'text-transform' );
			$body    = $matches[4];
		} elseif ( preg_match( '/^\.' . self::SCOPE . ' \.ssi-context-[a-f0-9]{12}\{([^{}]+)\}$/D', $rule, $matches ) ) {
			$allowed = array_values( self::context_property_map() );
			$body    = $matches[1];
		} else {
			return false;
		}
		foreach ( explode( ';', $body ) as $declaration ) {
			if ( ! preg_match( '/^([a-z-]+):(.+)$/D', $declaration, $parts ) || ! in_array( $parts[1], $allowed, true ) || ! self::safe_presentation_value( $parts[2] ) ) {
				return false;
			}
		}
		return true;
	}

	private static function safe_selector( string $selector, string $scope ): bool {
		if ( str_ends_with( $selector, ' > .wp-block-button__link > span' ) ) {
			return self::safe_selector( substr( $selector, 0, -strlen( ' > span' ) ), $scope );
		}
		$native_scope = $scope . '.ssi-native-form-topology';
		if ( str_contains( $selector, '.ssi-native-form-topology' ) ) {
			$parts   = explode( ', ', $selector );
			$allowed = array_map( static fn( string $suffix ): string => $native_scope . $suffix, self::grammar()['native_suffixes'] ?? array( '' ) );
			return count( $parts ) <= 2 && empty( array_diff( $parts, $allowed ) );
		}
		$field_control = self::surface( self::SURFACE_EDITOR )['field_control']['suffix'] ?? '';
		if ( '' !== $field_control && str_ends_with( $selector, $field_control ) ) {
			return self::safe_selector( substr( $selector, 0, -strlen( $field_control ) ), $scope );
		}
		// A select control's own padding is declared on the `<select>` element,
		// nested a level deeper than the generated node hook (an intervening
		// wrapper div sits between them), not on the control shell the node hook
		// otherwise addresses.
		if ( str_ends_with( $selector, ' select' ) ) {
			return self::safe_selector( substr( $selector, 0, -strlen( ' select' ) ), $scope );
		}
		// A choice option while its own input is checked or focused, that checked input, the mark drawn on it, or the option's text.
		if ( preg_match( '/^' . preg_quote( $scope, '/' ) . ' \.' . self::NODE . '(?::has\(> input:(?:checked|focus-visible)\)| > input:(?:checked|:before)| > span)$/D', $selector ) ) {
			return true;
		}
		// A checkbox input drawn as its source's visual proxy, while checked.
		if ( preg_match( '/^' . preg_quote( $scope, '/' ) . ' input\.' . self::NODE . ':checked$/D', $selector ) ) {
			return true;
		}
		// The same input under the editor's option hook, while checked.
		if ( preg_match( '/ > input\.[a-z][a-z0-9_-]{0,79}:checked$/D', $selector ) ) {
			return self::safe_selector( substr( $selector, 0, -strlen( ':checked' ) ), $scope );
		}
		if ( preg_match( '/^' . preg_quote( $scope, '/' ) . ' \.' . self::NODE . '(?:::placeholder|-destination-frame::before)$/D', $selector ) ) {
			return true;
		}
		// A label node hook inside the field row the front-end runtime rebuilds.
		if ( preg_match( '/^' . preg_quote( $scope, '/' ) . ' \.ssi-field-row > \.' . self::NODE . '$/D', $selector ) ) {
			return true;
		}
		// The bare scope is the block wrapper the provider renders at the source form's
		// own position, so it carries the form box's placement inside the page.
		// A generated node hook resolves to the control, and its provider `-wrap` copy
		// resolves to that control's field shell.
		// The provider form target addresses the flex container that holds the
		// fields, which is the form element when the scoped block wrapper wraps
		// it and the block wrapper itself when the provider's form wraps it (or
		// renders no form at all). One target therefore carries both spellings:
		// the form branch excludes itself whenever the block wrapper sits inside
		// it, and the wrapper branch excludes itself whenever the form is its
		// child, so the declarations land on exactly one element. The native
		// topology target keeps its wrapper branch excluding itself inside the
		// form, so that spelling stays admitted too.
		$parts = explode( ', ', $selector );
		if ( count( $parts ) > 2 ) {
			return false;
		}
		$suffix = self::grammar()['target_suffix'] ?? self::PORTABLE_TARGET;
		foreach ( $parts as $part ) {
			if ( ! preg_match( '/^' . preg_quote( $scope, '/' ) . $suffix . '$/D', $part ) ) {
				return false;
			}
		}
		return true;
	}
	private static function is_media_all( mixed $condition ): bool {
		return array(
			'kind'  => 'media',
			'query' => 'all',
		) === $condition;
	}

	/**
	 * One spelling of a source query. CSS ignores whitespace inside its
	 * parentheses and around its commas, and source stylesheets keep it
	 * (Squarespace's `(max-width:  767px )`).
	 */
	private static function canonical_condition( mixed $condition ): mixed {
		if ( ! is_array( $condition ) ) {
			return $condition;
		}
		if ( 'all' === ( $condition['kind'] ?? null ) && is_array( $condition['conditions'] ?? null ) ) {
			$condition['conditions'] = array_map( array( self::class, 'canonical_condition' ), $condition['conditions'] );
		} elseif ( in_array( $condition['kind'] ?? null, array( 'media', 'container' ), true ) && is_string( $condition['query'] ?? null ) ) {
			$condition['query'] = (string) preg_replace( array( '/\s+/', '/\( /', '/ \)/', '/ ?, ?/' ), array( ' ', '(', ')', ',' ), trim( $condition['query'] ) );
		}
		return $condition;
	}

	/** Whether a variant's patch reaches the overlay, or its condition drops it. */
	public static function emits_condition( mixed $condition ): bool {
		$condition = self::canonical_condition( $condition );
		return null === $condition || self::is_media_all( $condition ) || self::safe_condition( $condition );
	}

	private static function safe_condition( mixed $condition ): bool {
		if ( ! is_array( $condition ) ) {
			return false;
		}
		if ( 'state' === ( $condition['kind'] ?? null ) ) {
			return array(
				'kind'  => 'state',
				'state' => 'checked',
			) === $condition;
		}
		if ( in_array( $condition['kind'] ?? null, array( 'media', 'container' ), true ) ) {
			// A media query list holds when any of its queries does.
			$list = 'media' === $condition['kind'] ? '(?:,(?&query)){0,127}' : '';
			return array_keys( $condition ) === array( 'kind', 'query' ) && is_string( $condition['query'] ?? null ) && (bool) preg_match( '/^(?<query>' . self::MEDIA_FEATURE_QUERY . ')' . $list . '$/D', $condition['query'] );
		}
		return 'all' === ( $condition['kind'] ?? null ) && array_keys( $condition ) === array( 'kind', 'conditions' ) && is_array( $condition['conditions'] ) && count( $condition['conditions'] ) >= 2 && count( $condition['conditions'] ) <= 4 && array_is_list( $condition['conditions'] ) && ! array_filter( $condition['conditions'], static fn ( $part ): bool => ! self::safe_condition( $part ) );
	}
	private static function conditional_rule( array $condition, string $rule ): string {
		$conditions = 'all' === ( $condition['kind'] ?? null ) ? $condition['conditions'] : array( $condition );
		foreach ( array_reverse( $conditions ) as $part ) {
			$rule = '@' . $part['kind'] . ' ' . $part['query'] . '{' . $rule . '}';
		}
		return $rule;
	}

	/** @return array<string,string> */
	public static function layout_property_map(): array {
		return array(
			'display'             => 'display',
			'float'               => 'float',
			'position'            => 'position',
			'top'                 => 'top',
			'right'               => 'right',
			'bottom'              => 'bottom',
			'left'                => 'left',
			'width'               => 'width',
			'max_width'           => 'max-width',
			'height'              => 'height',
			'columns'             => 'grid-template-columns',
			'rows'                => 'grid-template-rows',
			'gap'                 => 'gap',
			'row_gap'             => 'row-gap',
			'column_gap'          => 'column-gap',
			'direction'           => 'flex-direction',
			'wrap'                => 'flex-wrap',
			'align_items'         => 'align-items',
			'align_content'       => 'align-content',
			'justify_content'     => 'justify-content',
			'align_self'          => 'align-self',
			'justify_self'        => 'justify-self',
			'order'               => 'order',
			'flex'                => 'flex',
			'flex_grow'           => 'flex-grow',
			'flex_shrink'         => 'flex-shrink',
			'flex_basis'          => 'flex-basis',
			'column'              => 'grid-column',
			'row'                 => 'grid-row',
			'area'                => 'grid-area',
			'margin_block_start'  => 'margin-block-start',
			'margin_block_end'    => 'margin-block-end',
			'margin_inline_start' => 'margin-inline-start',
			'margin_inline_end'   => 'margin-inline-end',
		) + self::box_property_map();
	}

	/**
	 * Source box facts a v3 layout graph assigns to the element that declares
	 * them. They stay on that element's provider target, never on an inner control.
	 *
	 * @return array<string,string>
	 */
	public static function box_property_map(): array {
		return array(
			'min_height'           => 'min-height',
			'margin_top'           => 'margin-top',
			'margin_right'         => 'margin-right',
			'margin_bottom'        => 'margin-bottom',
			'margin_left'          => 'margin-left',
			'padding'              => 'padding',
			'padding_top'          => 'padding-top',
			'padding_right'        => 'padding-right',
			'padding_bottom'       => 'padding-bottom',
			'padding_left'         => 'padding-left',
			'padding_block_start'  => 'padding-block-start',
			'padding_block_end'    => 'padding-block-end',
			'padding_inline_start' => 'padding-inline-start',
			'padding_inline_end'   => 'padding-inline-end',
		);
	}

	/** One to four box lengths; `min-height` and the longhands take exactly one. */
	private static function safe_box_value( string $fact, string $value ): bool {
		$tokens = \Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter::splitTopLevelWhitespace( trim( $value ) );
		if ( array() === $tokens || count( $tokens ) > ( 'padding' === $fact ? 4 : 1 ) ) {
			return false;
		}
		foreach ( $tokens as $token ) {
			if ( str_starts_with( $token, 'calc(' ) ? ! self::safe_calc_value( $token ) : ! preg_match( '/^(?:0|auto|-?(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)(?:px|rem|em|%|vw|vh|vmin|vmax|ch|ex|svh|dvh|lvh)|var\(--[a-zA-Z][a-zA-Z0-9_-]{0,79}\))$/D', $token ) ) {
				return false;
			}
			if ( str_starts_with( $token, '-' ) && ! str_starts_with( $fact, 'margin_' ) ) {
				return false;
			}
		}
		return 'auto' !== $value || 'min_height' === $fact || str_starts_with( $fact, 'margin_' );
	}

	private static function safe_value( string $fact, mixed $value ): bool {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return false;
		}
		$value = (string) $value;
		if ( '' === $value || strlen( $value ) > self::MAX_PRESENTATION_VALUE_BYTES || preg_match( '/(?:url\(|[;{}\\\\]|!important|expression\()/i', $value ) ) {
			return false;
		}
		if ( isset( self::box_property_map()[ $fact ] ) ) {
			return self::safe_box_value( $fact, $value );
		}
		if ( in_array( $fact, array( 'width', 'height', 'flex_basis' ), true ) && in_array( $value, array( 'min-content', 'max-content', 'fit-content' ), true ) ) {
			return true;
		}
		if ( in_array( $fact, array( 'rows', 'columns' ), true ) ) {
			$tracks = \Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter::splitTopLevelWhitespace( $value );
			if ( count( $tracks ) > 1 ) {
				return ! array_filter( $tracks, static fn( string $track ): bool => ! self::safe_value( 'width', $track ) );
			}
			if ( in_array( $value, array( 'min-content', 'max-content' ), true ) ) {
				return true;
			}
		}
		if ( 'display' === $fact && 'contents' === $value ) {
			return true;
		}
		// CSS permits fractional lengths without a leading zero; the source
		// stylesheet and the overlay express the same value either way.
		if ( 1 === preg_match( '/^\.[0-9]+(?:px|rem|em|%|vw|vh|fr)$/D', $value ) ) {
			$value = '0' . $value;
		}
		if ( in_array( $fact, array( 'display', 'direction', 'wrap', 'align_items', 'align_content', 'justify_content', 'align_self', 'justify_self' ), true ) ) {
			// Source stylesheets drive these keywords through their own custom properties.
			// The overlay references the property the preserved source CSS already defines
			// rather than resolving it to a guessed keyword, exactly as lengths already do.
			$keyword = '(?:flex|grid|block|inline-flex|row|row-reverse|column|column-reverse|wrap|nowrap|wrap-reverse|flex-start|flex-end|center|stretch|baseline|space-between|space-around|space-evenly|start|end)';
			return (bool) preg_match( '/^(?:' . $keyword . '|var\(--[a-zA-Z][a-zA-Z0-9_-]{0,79}(?:, ?' . $keyword . ')?\))$/D', $value );
		}
		if ( in_array( $fact, array( 'order', 'flex_grow', 'flex_shrink' ), true ) ) {
			return (bool) preg_match( '/^-?[0-9]+(?:\.[0-9]+)?$/D', $value );
		}
		if ( 'flex' === $fact ) {
			// `flex: 1` is the one-number form of the same shorthand (`1 1 0%`).
			return (bool) preg_match( '/^(?:none|(?:[0-9]+(?:\.[0-9]+)?)(?: [0-9]+(?:\.[0-9]+)?)?(?: (?:auto|0|(?:[0-9]+(?:\.[0-9]+)?)(?:px|rem|em|%|vw|vh)))?)$/D', $value );
		}
		// Only the projection's neutralizing float reset is supported.
		if ( 'float' === $fact ) {
			return 'none' === $value;
		}
		if ( 'position' === $fact ) {
			return in_array( $value, array( 'relative', 'static' ), true );
		}
		if ( in_array( $fact, array( 'top', 'right', 'bottom', 'left' ), true ) ) {
			return 'auto' === $value || self::safe_calc_value( $value ) || (bool) preg_match( '/^(?:0|-?[0-9]+(?:\.[0-9]+)?(?:px|rem|em|%|vw|vh))$/D', $value );
		}
		if ( 'z-index' === $fact ) {
			return '1' === $value;
		}
		if ( 'pointer-events' === $fact ) {
			return 'auto' === $value;
		}
		if ( in_array( $fact, array( 'column', 'row' ), true ) ) {
			return (bool) preg_match( '/^(?:auto|-1|[1-9][0-9]*|span [1-9][0-9]*)(?: ?\/ ?(?:auto|-1|[1-9][0-9]*|span [1-9][0-9]*))?$/D', $value );
		}
		if ( str_starts_with( $value, 'calc(' ) ) {
			return self::safe_calc_value( $value );
		}
		if ( 'area' === $fact ) {
			return (bool) preg_match( '/^(?:auto|[1-9][0-9]*|span [1-9][0-9]*)(?: ?\/ ?(?:auto|[1-9][0-9]*|span [1-9][0-9]*)){3}$/D', $value );
		}
		// A track size admits a bare zero alongside a unit-suffixed length, and
		// `repeat()` admits `minmax()` as its track argument - the exact shape
		// Tailwind's own `grid-cols-*` utilities compile every track list to
		// (`repeat(N, minmax(0, 1fr))`).
		$track = '(?:0|[0-9]+(?:\.[0-9]+)?(?:px|rem|em|%|vw|vh|fr))';
		return (bool) preg_match( '/^(?:var\(--[a-zA-Z][a-zA-Z0-9_-]{0,79}(?:, ?(?:0|[0-9]+(?:\.[0-9]+)?(?:px|rem|em|%|vw|vh)))?\)|auto|none|0|span [1-9][0-9]*|[1-9][0-9]*|(?:[0-9]+(?:\.[0-9]+)?)(?:px|rem|em|%|vw|vh|fr)|minmax\(' . $track . ', ?' . $track . '\)|repeat\([1-9][0-9]*, ?(?:' . $track . '|minmax\(' . $track . ', ?' . $track . '\))\))+(?: ?\/ ?[1-9][0-9]*)?$/D', $value );
	}
	/**
	 * A source length can be authored as an arithmetic expression, which the
	 * browser evaluates. Admit that expression when it carries only numbers,
	 * units, arithmetic operators, and balanced parentheses, so an authored
	 * `calc()` keeps its declared geometry instead of being dropped to the
	 * consuming runtime's own default.
	 */
	private static function safe_calc_value( string $value ): bool {
		// A compact source stylesheet can author a fractional number with no
		// leading zero (".25rem"), same as an ordinary decimal ("0.25rem").
		if ( ! preg_match( '/^calc\((?:\s|(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)(?:px|rem|em|%|vw|vh|fr)?|[-+*\/()])+\)$/D', $value ) ) {
			return false;
		}
		$depth = 0;
		foreach ( str_split( $value ) as $character ) {
			$depth += '(' === $character ? 1 : ( ')' === $character ? -1 : 0 );
			if ( $depth < 0 ) {
				return false;
			}
		}
		return 0 === $depth;
	}

	/** Adapter maps may select only these captured presentation properties. */
	public static function presentation_property_map(): array {
		$keys = array( 'appearance', 'background', 'background_color', 'border', 'border_color', 'border_style', 'border_width', 'border_top_color', 'border_right_color', 'border_bottom_color', 'border_left_color', 'border_top_style', 'border_right_style', 'border_bottom_style', 'border_left_style', 'border_top_width', 'border_right_width', 'border_bottom_width', 'border_left_width', 'border_radius', 'border_top_left_radius', 'border_top_right_radius', 'border_bottom_right_radius', 'border_bottom_left_radius', 'box_sizing', 'color', 'display', 'font_family', 'font_size', 'font_style', 'font_variant', 'font_weight', 'height', 'inset', 'letter_spacing', 'line_height', 'margin', 'margin_top', 'margin_right', 'margin_bottom', 'margin_left', 'margin_block_start', 'margin_block_end', 'margin_inline_start', 'margin_inline_end', 'max_width', 'min_height', 'min_width', 'padding', 'padding_top', 'padding_right', 'padding_bottom', 'padding_left', 'padding_block_start', 'padding_block_end', 'padding_inline_start', 'padding_inline_end', 'text_align', 'text_decoration', 'text_indent', 'text_transform', 'vertical_align', 'width', 'flex_shrink', 'position', 'transform' );
		$keys = array_merge( $keys, array( 'font', 'align_items', 'flex_direction', 'flex_wrap', 'gap', 'column_gap', 'justify_content' ) );
		$keys = array_merge( $keys, array( 'align_self', 'justify_self', 'top', 'right', 'bottom', 'left' ) );
		$keys = array_merge( $keys, array( 'flex', 'flex_basis', 'flex_grow', 'margin_block', 'margin_inline', 'order', 'z_index' ) );
		// A source can author vertical/horizontal padding through the same two-value
		// logical shorthand already admitted for margin above.
		$keys = array_merge( $keys, array( 'padding_block', 'padding_inline', 'grid_column', 'grid_row', 'grid_area' ) );
		// The producer reports a control's background longhands alongside its fill
		// (a `background-image:none` reset, say); url() values stay unsafe values.
		$keys = array_merge( $keys, array( 'background_image', 'background_position', 'background_repeat', 'background_size' ) );
		// A radio or checkbox's own paint visibility: a source can hide the native
		// dot or box and let its label paint the choice (see choice_paint_property_keys()).
		$keys = array_merge( $keys, self::choice_paint_property_keys() );
		// A choice option list takes the grid its source option group declares
		// (Static_Site_Importer_Form_Readable_Substitution::choice_row_presentation()).
		$keys = array_merge( $keys, array( 'grid_template_columns', 'grid_template_rows', 'row_gap' ) );
		// Whether a text area shows its resize handle, and how glyph edges are smoothed.
		$keys = array_merge( $keys, array( 'resize', '_webkit_font_smoothing', '_moz_osx_font_smoothing' ) );
		// The producer reports a shadow only for the chosen state of a choice's label.
		$keys[] = 'box_shadow';
		return array_combine( $keys, array_map( static fn( string $key ): string => str_replace( '_', '-', $key ), $keys ) );
	}

	public static function presentation_property_keys(): array {
		return array_diff_key( self::presentation_property_map(), array_flip( array_merge( array( 'flex_shrink', 'position', 'transform', 'box_shadow' ), self::choice_paint_property_keys() ) ) );
	}

	/**
	 * Paint-visibility facts the producer reports only on a radio or checkbox
	 * control role. They reach only a destination that renders that choice's own
	 * native input beside the option that paints it; every other destination
	 * leaves them out, like the positioned-control properties.
	 *
	 * @return array<int,string>
	 */
	public static function choice_paint_property_keys(): array {
		return array( 'opacity', 'visibility', 'clip', 'clip_path' );
	}

	/** Additional properties are valid only for explicitly declared positioned controls. */
	public static function positioned_control_presentation_property_keys(): array {
		return self::presentation_property_map();
	}

	/**
	 * Properties an explicitly declared positioned control's destination may
	 * carry but an ordinary control, label, or required-marker destination
	 * never may (see `presentation_property_keys()`).
	 *
	 * @return array<int,string>
	 */
	private static function positioned_control_only_presentation_property_keys(): array {
		return array_keys( array_diff_key( self::positioned_control_presentation_property_keys(), self::presentation_property_keys() ) );
	}

	/**
	 * Resolve overlapping declarations before the alphabetically keyed capture is
	 * serialized. Keep a stronger longhand after its shorthand: dropping the
	 * shorthand would also discard its non-conflicting components.
	 *
	 * The producer has already dropped every longhand its shorthand resets, and
	 * it groups provenance by property name, not by source order. Two rules of
	 * equal specificity therefore leave the captured longhand standing.
	 *
	 * @param array<string,string>              $styles Captured values.
	 * @param array<int,array<string,mixed>>    $provenance Source selector ownership.
	 * @param array<string,array<string,mixed>> $precedence Responsive cascade ranks.
	 * @return array<string,string>
	 */
	public static function resolve_presentation_cascade( array $styles, array $provenance, array $precedence = array() ): array {
		$ranks = array();
		foreach ( $provenance as $fact ) {
			$selector = $fact['selector'] ?? '';
			$weight   = '[style]' === $selector ? 10000 : 0;
			if ( class_exists( '\\Automattic\\BlocksEngine\\PhpTransformer\\Css\\CssSelectorMatcher' ) && '[style]' !== $selector ) {
				$parsed = \Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher::parse( $selector );
				$weight = \Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher::specificity( $parsed );
			}
			foreach ( $fact['properties'] ?? array() as $property ) {
				$ranks[ str_replace( '-', '_', $property ) ] = array( false, $weight, 0 );
			}
		}
		foreach ( $precedence as $property => $rank ) {
			$ranks[ str_replace( '-', '_', $property ) ] = array( $rank['important'], $rank['specificity'], $rank['source_order'] );
		}
		$shorthands = array(
			'background'    => array( 'background_color', 'background_image', 'background_position', 'background_repeat', 'background_size' ),
			'border'        => array( 'border_color', 'border_style', 'border_width' ),
			'border_color'  => array(),
			'border_style'  => array(),
			'border_width'  => array(),
			'border_radius' => array( 'border_top_left_radius', 'border_top_right_radius', 'border_bottom_right_radius', 'border_bottom_left_radius' ),
			'font'          => array( 'font_family', 'font_size', 'font_style', 'font_variant', 'font_weight', 'line_height' ),
			'flex'          => array( 'flex_basis', 'flex_grow', 'flex_shrink' ),
			'inset'         => array( 'top', 'right', 'bottom', 'left' ),
		);
		foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
			foreach ( array( 'color', 'style', 'width' ) as $component ) {
				$shorthands['border'][]                 = 'border_' . $side . '_' . $component;
				$shorthands[ 'border_' . $component ][] = 'border_' . $side . '_' . $component;
			}
		}
		foreach ( array( 'margin', 'padding' ) as $box ) {
			$shorthands[ $box ] = array_map( static fn( string $side ): string => $box . '_' . $side, array( 'top', 'right', 'bottom', 'left' ) );
			foreach ( array( 'block', 'inline' ) as $axis ) {
				$shorthands[ $box . '_' . $axis ] = array( $box . '_' . $axis . '_start', $box . '_' . $axis . '_end' );
			}
		}
		foreach ( $shorthands as $shorthand => $longhands ) {
			if ( ! isset( $styles[ $shorthand ] ) ) {
				continue;
			}
			foreach ( $longhands as $longhand ) {
				if ( isset( $styles[ $longhand ], $ranks[ $shorthand ], $ranks[ $longhand ] ) && $ranks[ $shorthand ] > $ranks[ $longhand ] ) {
					unset( $styles[ $longhand ] );
				}
			}
			// Move only overlapping declarations; unrelated facts retain their
			// stable producer order and do not churn existing overlay artifacts.
			$ordered = array();
			foreach ( $styles as $property => $value ) {
				if ( in_array( $property, $longhands, true ) && ! isset( $ordered[ $shorthand ] ) ) {
					$ordered[ $shorthand ] = $styles[ $shorthand ];
				}
				$ordered[ $property ] = $value;
			}
			$styles = $ordered;
		}
		return $styles;
	}

	private static function presentation_declarations( array $styles, int $index, string $role, array &$losses, array $properties = array(), array $aliases = array() ): array {
		$map          = self::presentation_property_map();
		$declarations = array();
		foreach ( $styles as $key => $value ) {
			if ( 'background_image' === $key ) {
				$value = self::inline_svg_image( $value );
			}
			if ( ! isset( $map[ $key ] ) || ! ( self::safe_presentation_value( $value ) || ( 'background_image' === $key && self::safe_glyph_image( $value ) ) ) ) {
				$losses[] = self::presentation_loss( 'unsafe_presentation_value', $index, $role );
				continue;
			}
			if ( ! in_array( $key, $properties, true ) ) {
				continue;
			}
			$declarations[] = $map[ $key ] . ':' . $value;
			if ( isset( $aliases[ $key ] ) ) {
				$declarations[] = $aliases[ $key ] . ':' . $value;
			}
		}
		return $declarations;
	}

	/** Compile one adapter-owned destination without knowing its provider or markup. */
	private static function compile_presentation_destinations( array $destinations, array $styles, int $index, string $role, ?array $condition, string $prefix, array &$rules, array &$operations, array &$losses, bool $emit_resets = true, float $grow = 0.0 ): void {
		$represented = array();
		$state       = 'state' === ( $condition['kind'] ?? null );
		$is_submit   = (bool) array_filter( $destinations, static fn( array $destination ): bool => str_contains( $destination['selector'], 'wp-block-button__link' ) || str_ends_with( $destination['selector'], ' .rich-text' ) );
		// The provider adds a flex item around the source button. Its percentage
		// width must resolve against a full row, not a shrink-to-fit label box.
		if ( ! $state && isset( $styles['width'] ) && ( '100%' === $styles['width'] || null !== $condition ) ) {
			$basis = '100%' === $styles['width'] ? '100%' : 'auto';
			foreach ( $destinations as $destination ) {
				$suffix = ' > .wp-block-button__link';
				if ( str_ends_with( $destination['selector'], $suffix ) ) {
					$wrapper = substr( $destination['selector'], 0, -strlen( $suffix ) );
					$rule    = self::surface_selector( $prefix, self::authoritative_presentation_selector( $wrapper ) ) . '{flex-basis:' . $basis . '}';
					$rules[] = null !== $condition ? self::conditional_rule( $condition, $rule ) : $rule;
				}
			}
		}
		foreach ( $destinations as $destination ) {
			$represented = array_merge( $represented, $destination['properties'] );
			// A state patch paints only the destinations that state a selector for it.
			if ( $state ) {
				if ( ! isset( $destination['checked'] ) ) {
					continue;
				}
				$destination['selector'] = $destination['checked'];
			}
			$emit_styles = $styles;
			// The provider field shell now occupies the source control's flex
			// slot. Auto width on its non-flex-item child would instead use the
			// native control's intrinsic width; let that child fill the slot. A
			// responsive patch restating `width:auto` grows by the base factor.
			if ( ! $is_submit && 'control' === $role && 'auto' === ( $styles['width'] ?? null ) && $grow > 0 && in_array( 'width', $destination['properties'], true ) && preg_match( '/ \.' . self::NODE . '$/D', $destination['selector'] ) ) {
				$emit_styles['width'] = '100%';
			}
			if ( isset( $destination['width'] ) ) {
				$emit_styles['width'] = $destination['width'];
			}
			if ( str_ends_with( (string) ( $destination['selector'] ?? '' ), ' > .wp-block-button__link' ) ) {
				$emit_styles = array_diff_key( $styles, array_flip( array( 'position', 'inset', 'top', 'right', 'bottom', 'left' ) ) );
				// The link is the source button's inner box, so its display is the
				// button's own, blockified the way CSS blockifies the item of a flex
				// or grid container and an absolutely positioned box. A display that
				// blockifies back to `block` is the destination reset's own value, so
				// the fact drops and the reset keeps stating it.
				if ( isset( $emit_styles['display'] ) && is_string( $emit_styles['display'] ) ) {
					$blockified = self::blockified_display( $emit_styles['display'] );
					if ( 'block' === $blockified ) {
						unset( $emit_styles['display'] );
					} else {
						$emit_styles['display'] = $blockified;
					}
				}
			}
			// The control's display lays out its own label and icon. The provider
			// box around a select holds one child instead, which a flex or grid
			// box would shrink to the longest option: keep the outer type only.
			if ( isset( $emit_styles['display'] ) && in_array( $destination['selector'] . ' select', array_column( $destinations, 'selector' ), true ) ) {
				$emit_styles['display'] = array(
					'flex'        => 'block',
					'grid'        => 'block',
					'inline-flex' => 'inline-block',
					'inline-grid' => 'inline-block',
				)[ $emit_styles['display'] ] ?? $emit_styles['display'];
			}
			// A `revert` fact asks for the browser default (Blocks Engine states a
			// native button's unstated border this way). When this rule's own
			// reset already covers that property, the reset is the surface's
			// realisation of that default: `border:revert` on the front end's
			// native button, the explicit button border on the editor's RichText
			// stand-in, where `revert` would reach no button default at all.
			if ( null === $condition && $emit_resets && ! empty( $destination['resets'] ) ) {
				foreach ( $emit_styles as $fact => $value ) {
					if ( 'revert' !== $value ) {
						continue;
					}
					$property = str_replace( '_', '-', (string) $fact );
					foreach ( array_keys( $destination['resets'] ) as $reset ) {
						if ( $reset === $property || str_starts_with( $property, $reset . '-' ) ) {
							unset( $emit_styles[ $fact ] );
							break;
						}
					}
				}
			}
			$source_declarations = self::presentation_declarations( $emit_styles, $index, $role, $losses, $destination['properties'], $destination['aliases'] ?? array() );
			$reset_declarations  = array();
			// Provider defaults need one base reset. A responsive patch must carry
			// only its authored changes; repeating the reset in every media query
			// otherwise overrides a complete base font family or line-height.
			foreach ( null === $condition && $emit_resets ? ( $destination['resets'] ?? array() ) : array() as $property => $value ) {
				// An explicit source declaration is authoritative over a provider-default
				// neutralization at the same destination, as emitted: the submit link's
				// display fact is its blockified form, and one blockified back to
				// `block` was dropped above so the reset keeps stating it.
				if ( 'required_marker' !== $role && in_array( str_replace( '-', '_', $property ), $destination['properties'], true ) && array_key_exists( str_replace( '-', '_', $property ), $emit_styles ) ) {
					continue;
				}
				$reset_declarations[] = $property . ':' . $value;
			}
			// Resets release provider defaults first; authored declarations then own
			// their exact longhand/shorthand box, including over a reset shorthand.
			$declarations = array_merge( $reset_declarations, $source_declarations );
			// A font shorthand reset leads, so every font longhand after it wins;
			// an authored font shorthand has already replaced it above.
			$font_reset = isset( $destination['resets']['font'] ) ? 'font:' . $destination['resets']['font'] : null;
			if ( null !== $font_reset && in_array( $font_reset, $reset_declarations, true ) ) {
				$declarations = array_merge( array( $font_reset ), array_values( array_diff( $declarations, array( $font_reset ) ) ) );
			}
			if ( empty( $declarations ) ) {
				continue;
			}
			if ( 'important' === ( $destination['priority'] ?? '' ) ) {
				$declarations = array_map( static fn( string $declaration ): string => $declaration . '!important', $declarations );
			}
			// Core saves native settings on the wrapper or its inner link, depending
			// on the rendering surface. Imported paint and wrapper resets are only
			// fallbacks: neither may defeat an explicit inspector setting.
			// Ordinary provider declarations keep their existing cascade; only
			// forced presentation needs exclusions to yield to inline settings.
			$groups = array();
			foreach ( $declarations as $declaration ) {
				$property = explode( ':', $declaration, 2 )[0];
				$guard    = '';
				// Every longhand the font shorthand resets shares its guard, so it
				// follows the leading font reset inside the same rule.
				if ( $is_submit && 'important' === ( $destination['priority'] ?? '' ) && ( 'font' === $property || str_starts_with( $property, 'font-' ) || 'line-height' === $property ) ) {
					$guard = ':not([style*="font"]):not(.has-custom-font-size):not([class*="-font-size"])';
				} elseif ( $is_submit && 'important' === ( $destination['priority'] ?? '' ) && ( 'padding' === $property || str_starts_with( $property, 'padding-' ) ) ) {
					$guard = ':not([style*="padding"])';
				} elseif ( $is_submit && 'important' === ( $destination['priority'] ?? '' ) && ( in_array( $property, array( 'letter-spacing', 'text-transform' ), true ) || str_ends_with( $property, '-radius' ) ) ) {
					// Core saves a button's tracking, case and corners inline on its
					// link; the imported value is only the fallback for them. A
					// single corner shares the shorthand's guard, or the shorthand's
					// more specific rule would square it.
					$guard = ':not([style*="' . ( str_ends_with( $property, '-radius' ) ? 'radius' : $property ) . '"])';
				} elseif ( 'color' === $property && str_contains( $destination['selector'], ' > .wp-block-button__link' ) ) {
					// Core saves a button's text colour on its link as
					// `has-text-color`; the imported paint of the link and its
					// caption element is only the fallback for it.
					$guard = self::TEXT_COLOR_GUARD;
				} elseif ( 'color' === $property && str_starts_with( explode( ':', $declaration, 2 )[1], 'inherit' ) ) {
					// A colour that defers to the parent's paint never overrides
					// an element's own saved colour: the editor renders every
					// phone destination class on the block that saves it.
					$guard = self::TEXT_COLOR_GUARD;
				}
				$groups[ $guard ][] = $declaration;
			}
			foreach ( $groups as $guard => $group ) {
				$selector = self::authoritative_presentation_selector( $destination['selector'] );
				if ( '' !== $guard && self::TEXT_COLOR_GUARD !== $guard && ! str_contains( $destination['selector'], 'wp-block-button__link' ) && ! str_ends_with( $destination['selector'], ' .rich-text' ) ) {
					// Wrapper resets must yield too. Keep the provider's wrapper
					// target intact and exclude only its explicitly styled instance.
					$selector = preg_replace( '/^(\\.' . self::SCOPE . ')/', '$1:not(:has(' . substr( $destination['selector'], strpos( $destination['selector'], ' ' ) + 1 ) . ':not(' . $guard . ')))', $selector, 1 );
				} elseif ( self::TEXT_COLOR_GUARD === $guard && str_ends_with( $selector, ' > .wp-block-button__link > span' ) ) {
					$selector = substr( $selector, 0, -strlen( ' > span' ) ) . $guard . ' > span';
				} else {
					$selector .= $guard;
				}
				$rule    = self::surface_selector( $prefix, $selector ) . '{' . implode( ';', $group ) . '}';
				$rules[] = null === $condition || $state ? $rule : self::conditional_rule( $condition, $rule );
			}
			$operations[] = self::presentation_operation( $index, $role, $destination['selector'], null !== $condition && ! $state );
			// A select that draws its own arrow, native or painted, replaces the
			// provider's decorative chevron inside the same hook. The editor's
			// toggle is not a select, so only a painted arrow shows there.
			$dropdown_reset = self::grammar()['dropdown_icon_rule'] ?? '';
			$is_select      = str_ends_with( $destination['selector'], ' select' );
			if ( '' !== $dropdown_reset && ( ( $is_select && preg_grep( '/^appearance:auto(?:!important)?$/', $declarations ) ) || ( isset( $destination['dropdown'] ) && self::paints_own_arrow( $source_declarations ) ) ) ) {
				$hook    = $is_select ? substr( $destination['selector'], 0, -strlen( ' select' ) ) : $destination['selector'];
				$icon    = self::surface_selector( $prefix, self::authoritative_presentation_selector( $hook ) ) . $dropdown_reset;
				$rules[] = null === $condition || $state ? $icon : self::conditional_rule( $condition, $icon );
			}
		}
		// The provider may give its buttons a full-row basis on phones. A source
		// button with neither a full width nor a flex basis of its own has the
		// initial basis, so its wrapper restates it.
		if ( null === $condition && '100%' !== ( $styles['width'] ?? null ) && ! isset( $styles['flex'] ) && ! isset( $styles['flex_basis'] ) ) {
			$suffix = ' > .wp-block-button__link';
			foreach ( $destinations as $destination ) {
				if ( str_ends_with( $destination['selector'], $suffix ) ) {
					$wrapper = substr( $destination['selector'], 0, -strlen( $suffix ) );
					$rules[] = self::surface_selector( $prefix, self::authoritative_presentation_selector( $wrapper ) ) . '{flex-basis:auto}';
					break;
				}
			}
		}
		// A captured property outside every ordinary destination's own vocabulary
		// (see `positioned_control_only_presentation_property_keys()`) is not a
		// coverage gap: no non-positioned control, label, or required-marker
		// destination for any field is ever allowed to carry it, so its absence
		// here is the documented, universal exclusion working as designed, not a
		// per-field fidelity regression worth declining provider materialization
		// over. Only a property this role's own vocabulary could have carried,
		// yet no destination actually represented, is a genuine structure
		// mismatch.
		if ( array_diff( array_keys( $styles ), $represented, self::positioned_control_only_presentation_property_keys() ) ) {
			$losses[] = self::presentation_loss( 'provider_structure_mismatch', $index, $role );
		}
	}

	/**
	 * Whether a select hides its native arrow and paints an image once in its place.
	 *
	 * An image that repeats fills the box, so it is no arrow.
	 *
	 * @param array<int,string> $declarations Emitted source declarations.
	 */
	private static function paints_own_arrow( array $declarations ): bool {
		$paint = implode( ';', array_filter( $declarations, static fn( string $declaration ): bool => str_starts_with( $declaration, 'background' ) ) );
		return in_array( 'appearance:none', $declarations, true )
			&& 1 === preg_match( '/(?:url|gradient)\(/i', $paint )
			&& str_contains( $paint, 'no-repeat' );
	}

	/** The blockified inner display type a submit link takes from its source button. */
	private static function blockified_display( string $display ): string {
		return match ( strtolower( trim( $display ) ) ) {
			'flex', 'inline-flex' => 'flex',
			'grid', 'inline-grid' => 'grid',
			default               => 'block',
		};
	}

	private static function safe_presentation_aliases( mixed $aliases, array $properties ): bool {
		if ( ! is_array( $aliases ) || ! self::has_only_keys( $aliases, $properties ) ) {
			return false;
		}
		foreach ( $aliases as $property => $alias ) {
			if ( ! is_string( $property ) || ! is_string( $alias ) || ! preg_match( '/^--[a-z][a-z0-9-]{0,79}$/D', $alias ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Resets that may only release a source's hiding or a provider default
	 * back to a plain element's initial box (a checkbox drawn as its source's
	 * visual proxy), each to its one admitted value.
	 */
	private const RELEASE_RESETS = array(
		'opacity'       => '1',
		'visibility'    => 'visible',
		'clip-path'     => 'none',
		'position'      => 'relative',
		'inset'         => 'auto',
		'box-sizing'    => 'content-box',
		'border-radius' => '0',
		'overflow'      => 'hidden',
	);

	private static function safe_presentation_resets( mixed $resets ): bool {
		if ( array(
			'color'   => 'revert-layer',
			'opacity' => 'revert-layer',
		) === $resets ) {
			return true;
		}
		if ( ! is_array( $resets ) || ! self::has_only_keys( $resets, array( 'flex', 'min-width', 'max-width', 'min-height', 'padding', 'border', 'background', 'text-indent', 'font-family', 'font-size', 'font-weight', 'font', 'margin', 'margin-block', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'margin-block-start', 'margin-block-end', 'margin-inline-start', 'margin-inline-end', 'line-height', 'gap', 'display', 'flex-direction', 'align-items', 'align-self', 'order', 'width', 'height', 'appearance', 'transform', 'word-break', 'color', 'letter-spacing', 'text-transform', 'box-shadow', 'outline', 'outline-offset', ...array_keys( self::RELEASE_RESETS ), ...( self::grammar()['reset_properties'] ?? array() ) ) ) ) {
			return false;
		}
		foreach ( $resets as $property => $value ) {
			// A transform or word-break reset may only release the provider's own
			// default, and a colour reset may only defer to the parent's paint.
			// Tracking, case and corners may also revert to the control default;
			// tracking and case may defer to the parent's text.
			if ( ! is_string( $property ) || ! self::safe_presentation_value( $value ) || ( isset( self::RELEASE_RESETS[ $property ] ) && self::RELEASE_RESETS[ $property ] !== $value && ( 'border-radius' !== $property || 'revert' !== $value ) ) || ( in_array( $property, array( 'letter-spacing', 'text-transform' ), true ) && ! in_array( $value, array( 'revert', 'inherit' ), true ) ) || ( 'transform' === $property && 'none' !== $value ) || ( 'word-break' === $property && 'normal' !== $value ) || ( 'color' === $property && 'inherit' !== $value ) ) {
				return false;
			}
		}
		return true;
	}

	private static function authoritative_presentation_selector( string $selector ): string {
		return preg_replace( '/^(\.' . self::SCOPE . ')/', '$1$1', $selector, 1 ) ?? $selector;
	}

	/** A captured CSS value admitted into provider output must stay a plain declaration value. */
	public static function safe_presentation_value( mixed $value ): bool {
		return is_string( $value ) && '' !== trim( $value ) && strlen( $value ) <= self::MAX_PRESENTATION_VALUE_BYTES && ! preg_match( '/(?:url\(|@import|[;{}\\\\]|!important|expression\(|javascript:)/i', $value ) && (bool) preg_match( "~^[a-zA-Z0-9_#%.,()\\s+\\-*/'\"]+$~D", $value );
	}

	/**
	 * A choice proxy's glyph painted as an image: a percent-encoded standalone
	 * SVG data URI and nothing else, so no quote, parenthesis, semicolon or
	 * brace can leave the value. The decoded document must still be passive SVG.
	 */
	public static function safe_glyph_image( mixed $value ): bool {
		if ( ! is_string( $value ) || strlen( $value ) > self::MAX_GLYPH_IMAGE_BYTES || ! preg_match( '/^' . self::GLYPH_IMAGE . '$/D', $value, $matches ) ) {
			return false;
		}
		$markup = rawurldecode( $matches[1] );
		if ( ! str_starts_with( $markup, '<svg xmlns="http://www.w3.org/2000/svg"' ) || str_contains( $markup, '<?' ) || preg_match( '/<script|\son[a-z]+\s*=|href\s*=|url\(/i', $markup ) ) {
			return false;
		}
		return ! class_exists( '\\Automattic\\BlocksEngine\\PhpTransformer\\HtmlToBlocks\\Support\\SourceDom' ) || \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom::isSafeInlineSvgMarkup( $markup );
	}

	/**
	 * An authored inline SVG background, such as a select's arrow, in the one
	 * encoding safe_glyph_image() admits. Sources write the same document as
	 * base64, percent-encoded or plain text. Any other value is returned as is.
	 */
	private static function inline_svg_image( mixed $value ): mixed {
		if ( ! is_string( $value ) || ! preg_match( '/^url\(\s*(["\']?)data:image\/svg\+xml((?:;[a-z0-9=_-]+)*),(.*)\1\s*\)$/Dis', trim( $value ), $matches ) ) {
			return $value;
		}
		$markup = preg_match( '/;base64$/i', $matches[2] ) ? base64_decode( rawurldecode( $matches[3] ), true ) : rawurldecode( $matches[3] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes an authored image, which safe_glyph_image() then validates.
		if ( ! is_string( $markup ) ) {
			return $value;
		}
		$markup = preg_replace( '/^<svg\b([^>]*?)\sxmlns=(["\'])http:\/\/www\.w3\.org\/2000\/svg\2/', '<svg xmlns="http://www.w3.org/2000/svg"$1', trim( $markup ) ) ?? $markup;
		$image  = self::glyph_image( $markup );
		return self::safe_glyph_image( $image ) ? $image : $value;
	}

	/** The SVG glyph image a choice proxy's checkmark compiles to, for a validated standalone document. */
	public static function glyph_image( string $markup ): string {
		return 'url("data:image/svg+xml,' . rawurlencode( $markup ) . '")';
	}

	private static function presentation_operation( int $index, string $role, string $target, bool $responsive ): array {
		return array_filter( array(
			'dimension'   => 'presentation',
			'strategy'    => 'provider_presentation_transposition',
			'node_hash'   => hash( 'sha256', 'control-' . $index . ':' . $role ),
			'target_hash' => hash( 'sha256', $target ),
			'responsive'  => $responsive ? true : null,
		), static fn( $value ): bool => null !== $value );
	}

	private static function presentation_loss( string $reason, int $index, string $role ): array {
		return array(
			'dimension'   => 'presentation',
			'reason_code' => $reason,
			'node_hash'   => hash( 'sha256', 'control-' . $index . ':' . $role ),
		);
	}

	private static function has_only_keys( array $value, array $keys ): bool {
		return ! array_diff( array_keys( $value ), $keys );
	}
}
