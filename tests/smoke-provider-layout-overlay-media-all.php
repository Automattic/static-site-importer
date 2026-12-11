<?php
/**
 * A presentation variant under a stylesheet's implicit `media="all"` wrapper
 * holds at every width. A device-split capture tags each device stylesheet that
 * way, so the submit button's whole resting style (fill, text colour, corners)
 * arrives as such a variant. It must compile as an unconditional rule instead
 * of being recorded as a responsive loss and dropped.
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/fixtures/integration-modules.php';
if ( ! class_exists( 'Static_Site_Importer_Form_Presentation_Overlay' ) ) {
	require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-form-presentation-overlay.php';
}

$assertions = 0;
$assert     = static function ( bool $condition, string $message ) use ( &$assertions ): void {
	++$assertions;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};

$scope = '.ssi-form-123456789abc';
$graph = array(
	'nodes' => array(
		array(
			'id'     => 'form',
			'layout' => array(
				'display'   => 'flex',
				'direction' => 'column',
			),
		),
	),
);
$map   = array(
	'schema'               => Static_Site_Importer_Form_Presentation_Overlay::MAP_SCHEMA,
	'provider'             => 'synthetic',
	'scope'                => $scope,
	'targets'              => array(
		array(
			'node'         => 'form',
			'selector'     => $scope . ' > form.provider-form',
			'capabilities' => array( 'container_layout' ),
		),
	),
	'presentation_targets' => array(
		array(
			'index'        => 0,
			'destinations' => array(
				array(
					'role'       => 'control',
					'selector'   => $scope . ' .ssi-node-000000000000 > .wp-block-button__link',
					'properties' => array( 'background_color', 'color', 'border_radius', 'font_size' ),
				),
			),
		),
	),
);
$presentation_graph = array(
	'controls' => array(),
	'variants' => array(
		array(
			'index'       => 0,
			'role'        => 'control',
			'condition'   => array(
				'kind'  => 'media',
				'query' => 'all',
			),
			'style_patch' => array(
				'background_color' => 'rgba(0,87,225,1)',
				'color'            => 'rgb(255,255,255)',
				'border_radius'    => '0px',
			),
		),
		array(
			'index'       => 0,
			'role'        => 'control',
			'condition'   => array(
				'kind'  => 'media',
				'query' => '(max-width:767px)',
			),
			'style_patch' => array( 'font_size' => '14px' ),
		),
	),
);

$compiled = Static_Site_Importer_Form_Presentation_Overlay::compile( $graph, $map, $presentation_graph );
$css      = (string) ( $compiled['css'] ?? '' );
$assert( ! str_contains( (string) json_encode( $compiled['losses'] ?? array() ), 'responsive_layout_ownership' ), 'a media="all" variant is not recorded as a responsive loss: ' . json_encode( $compiled['losses'] ?? array() ) );
$assert( 1 === preg_match( '/(?:^|\})[^@{}]*\.ssi-node-000000000000 > \.wp-block-button__link\{[^}]*background-color:rgba\(0,87,225,1\)/', $css ), 'the media="all" patch compiles outside any at-rule: ' . $css );
$assert( ! str_contains( $css, '@media all' ), 'no @media all wrapper is emitted: ' . $css );
$assert( 1 === preg_match( '/@media \(max-width:767px\)\{[^{}]*\.ssi-node-000000000000 > \.wp-block-button__link\{[^}]*font-size:14px/', $css ), 'a real breakpoint stays conditional: ' . $css );
$assert( null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $compiled['overlay'] ), 'the overlay is admitted' );



// A promoted `media all` patch follows the base rule, so it must carry only its
// own declarations. Repeating the destination's provider resets there would
// undo the authored base values (font-family/line-height back to `revert`).
$map['presentation_targets'][0]['destinations'][0]['properties'][] = 'font_family';
$map['presentation_targets'][0]['destinations'][0]['properties'][] = 'line_height';
$map['presentation_targets'][0]['destinations'][0]['resets']       = array(
	'font-family' => 'revert',
	'line-height' => 'revert',
);
$with_base = array(
	'controls' => array(
		array(
			'index'   => 0,
			'control' => array(
				'styles' => array(
					'font_family' => 'Inter',
					'line_height' => '1.5',
				),
			),
		),
	),
	'variants' => array(
		array(
			'index'       => 0,
			'role'        => 'control',
			'condition'   => array(
				'kind'  => 'media',
				'query' => 'all',
			),
			'style_patch' => array( 'background_color' => 'rgb(1,2,3)' ),
		),
	),
);
$based = (string) ( Static_Site_Importer_Form_Presentation_Overlay::compile( $graph, $map, $with_base )['css'] ?? '' );
$assert( str_contains( $based, 'font-family:Inter;line-height:1.5' ) && str_contains( $based, 'background-color:rgb(1,2,3)' ), 'base and promoted patch both compile: ' . $based );
$assert( ! str_contains( $based, 'revert' ), 'a promoted media all patch does not repeat provider resets after the base rule: ' . $based );

// Without a base pass the provider resets are emitted once, ahead of the patch.
$without_base = array( 'variants' => $with_base['variants'] );
$alone        = (string) ( Static_Site_Importer_Form_Presentation_Overlay::compile( $graph, $map, $without_base )['css'] ?? '' );
$assert( 1 === substr_count( $alone, 'font-family:revert' ) && strpos( $alone, 'font-family:revert' ) < strpos( $alone, 'background-color:rgb(1,2,3)' ), 'resets are emitted once, before the promoted patch: ' . $alone );

// A range stated as an `and` chain of features is a real breakpoint too.
$range        = array(
	'controls' => array(),
	'variants' => array(
		array(
			'index'       => 0,
			'role'        => 'control',
			'condition'   => array(
				'kind'  => 'media',
				'query' => 'screen and (min-width: 1px) and (max-width: 750px)',
			),
			'style_patch' => array( 'font_size' => '15px' ),
		),
	),
);
$range_result = Static_Site_Importer_Form_Presentation_Overlay::compile( $graph, $map, $range );
$assert( 1 === preg_match( '/@media screen and \(min-width: 1px\) and \(max-width: 750px\)\{[^{}]*\.ssi-node-000000000000 > \.wp-block-button__link\{[^}]*font-size:15px/', (string) ( $range_result['css'] ?? '' ) ), 'an and-chained range compiles as its own breakpoint: ' . json_encode( $range_result ) );
$assert( null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $range_result['overlay'] ), 'the range overlay is admitted' );

// Squarespace sizes its buttons per orientation, in a query list, with the
// whitespace its stylesheet keeps; each query compiles in one spelling.
$oriented        = array(
	'controls' => array(),
	'variants' => array_map(
		static fn( string $query, string $size ): array => array(
			'index'       => 0,
			'role'        => 'control',
			'condition'   => array(
				'kind'  => 'media',
				'query' => $query,
			),
			'style_patch' => array( 'font_size' => $size ),
		),
		array( 'screen and (max-width:  767px ) and (orientation: portrait)', 'screen and (min-width:  768px ),screen and (orientation:landscape)' ),
		array( '16px', '17.68px' )
	),
);
$oriented_result = Static_Site_Importer_Form_Presentation_Overlay::compile( $graph, $map, $oriented );
$oriented_css    = (string) ( $oriented_result['css'] ?? '' );
$assert( str_contains( $oriented_css, '@media screen and (max-width: 767px) and (orientation: portrait){' ) && str_contains( $oriented_css, '@media screen and (min-width: 768px),screen and (orientation:landscape){' . $scope . $scope . ' .ssi-node-000000000000 > .wp-block-button__link{font-size:17.68px' ), 'orientation queries and query lists compile as breakpoints: ' . json_encode( $oriented_result ) );
$assert( null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $oriented_result['overlay'] ), 'the oriented overlay is admitted' );

echo "provider layout overlay media all smoke passed ({$assertions} assertions)\n";
