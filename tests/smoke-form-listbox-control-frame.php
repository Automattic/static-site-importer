<?php
/**
 * Regression for #4286: a painted frame holding a combobox, its captured
 * option list and a trailing icon frames the control and its decoration alone,
 * with the caption above it, on the front end and in the editor.
 *
 * `--browser-fixture` prints both surfaces for the editor browser test.
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once __DIR__ . '/fixtures/form-jetpack-render.php';
require_once dirname( __DIR__ ) . '/vendor/automattic/blocks-engine-php-transformer/php-transformer.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$marker  = 'ssi-control-frame';
$fixture = (string) file_get_contents( __DIR__ . '/fixtures/form-listbox-control-frame.html' );
$seed    = static function ( string $html ): array {
	$compiled = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray();
	$valid    = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => array( $compiled['fallbacks'][0] ?? array() ) ) );
	$row      = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $valid['forms'] ?? array() ) )['forms'][0] ?? array();
	$blocks   = ssi_role_box_parse_blocks( (string) ( $row['block_markup'] ?? '' ) );
	$overlay  = $row['provider_layout_overlay_css'] ?? array();
	return array(
		'markup'  => (string) ( $row['block_markup'] ?? '' ),
		'blocks'  => $blocks,
		'front'   => isset( $blocks[0] ) ? ssi_role_box_render_form( $blocks[0] ) : '',
		'css'     => (string) ( $overlay['css'] ?? '' ),
		'editor'  => (string) ( $overlay['editor_css'] ?? '' ),
		'overlay' => $overlay,
	);
};
$form    = $seed( $fixture );

if ( in_array( '--browser-fixture', $argv, true ) ) {
	// Jetpack's editor DOM: the field block holds its label and input blocks.
	$render = static function ( array $block ) use ( &$render ): string {
		$class    = ssi_role_box_esc( $block['attrs']['className'] ?? '' );
		$children = implode( '', array_map( $render, $block['innerBlocks'] ?? array() ) );
		if ( str_ends_with( $block['name'], '/layout-shell' ) ) {
			$open = $close = '';
			foreach ( $block['attrs']['wrappers'] as $wrapper ) {
				$open .= '<' . $wrapper['tagName'] . ' class="' . ssi_role_box_esc( $wrapper['attributes']['class'] ?? '' ) . '">';
				$close = '</' . $wrapper['tagName'] . '>' . $close;
			}
			return $open . $children . $close;
		}
		if ( 'core/image' === $block['name'] || 'core/paragraph' === $block['name'] ) {
			return $block['innerHTML'];
		}
		$hidden = isset( $block['attrs']['metadata']['blocksEngineRuntimeAttributes']['hidden'] ) ? ' hidden' : '';
		return match ( $block['name'] ) {
			'jetpack/input'      => '<input class="' . $class . '">',
			'jetpack/label'      => '<div class="wp-block-jetpack-label ' . $class . '"><label>' . ssi_role_box_esc( $block['attrs']['label'] ?? '' ) . '</label></div>',
			'jetpack/field-text' => '<div class="' . $class . '"><div class="jetpack-field__control">' . $children . '</div></div>',
			default              => '<div class="' . $class . '"' . $hidden . '>' . $children . '</div>',
		};
	};
	preg_match( '/<style>(.*?)<\/style>/s', $fixture, $style );
	echo json_encode( array( 'source' => $style[1], 'css' => $form['css'], 'editorCss' => $form['editor'], 'front' => $form['front'], 'editor' => $render( $form['blocks'][0] ) ), JSON_THROW_ON_ERROR );
	exit( 0 );
}

// Blocks Engine lowers the frame to a core Group or to a shell that keeps the
// source tag. Either is one element that carries the source class.
$element = static fn ( string $class ): string => '<(?:div|span) class="(?:[^"]*\s)?' . $class . '(?:\s[^"]*)?"[^>]*>';
$checks  = array();
$front   = $form['front'];
$hook    = preg_match( '/<(?:div|span) class="(?:[^"]*\s)?pill (?:[^"]*\s)?([a-z0-9_-]+-destination-frame)(?:\s[^"]*)?"/', $front, $match ) ? $match[1] : 'missing-frame-hook';
$paint  = 'background-color:rgb(250,250,240);border:1px solid rgb(51,51,51);border-radius:4px';

// Front end.
$checks['the caption renders before the painted box'] = 1 === preg_match( '/<label[^>]*>Country\*<\/label>\s*(?:' . $element( 'slot' ) . ')?' . $element( 'pill' ) . '/', $front );
$checks['the box holds the control, its list and its icon alone'] = 1 === preg_match( '/' . $element( 'pill' ) . $element( 'entry' ) . '\s*<input\b[^>]*name=\'g1-field-0\'[^>]*>\s*<div class="[^"]*\bchoices\b[^"]*" hidden>.*?<\/div><\/div><\/div><div class="[^"]*\btrail\b[^"]*"><figure\b.*?<\/figure><\/div><\/(?:div|span)>/s', $front );
$checks['the marker does not reach the front end'] = str_contains( $form['markup'], $marker ) && ! str_contains( $front, $marker );
$checks['the frame alone takes the frame paint']  = str_contains( $form['css'], ' .' . $hook . '{' ) && 1 === substr_count( $form['css'], 'rgb(250,250,240)' );

// Editor.
$checks['the editor paints the control row of the frame'] = 1 === preg_match( '/\.' . $hook . '::before\{[^}]*rgb\(250,250,240\)/', $form['editor'] ) && 1 === substr_count( $form['editor'], 'rgb(250,250,240)' );
$checks['the editor frame puts the caption in a row of its own'] = str_contains( $form['editor'], ' .' . $hook . '{display:grid!important;grid-template-columns:minmax(0,1fr) auto!important;grid-template-rows:auto auto!important' );
$checks['the overlay stays admitted'] = null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $form['overlay'] );
$checks['the saved option list stays hidden'] = 1 === preg_match( '/<!-- wp:core\/group \{"className":"choices"[^>]*"blocksEngineRuntimeAttributes":\{"hidden":""\}/', $form['markup'] );

// A frame whose own outermost element is the painted span.
$span = $seed( str_replace( array( '<div class="slot">', '</span></span></div></div>' ), array( '', '</span></span></div>' ), $fixture ) );
$checks['a span frame moves around its control'] = 1 === preg_match( '/<\/label>\s*' . $element( 'pill' ) . $element( 'entry' ) . '/', $span['front'] ) && ! str_contains( $span['front'], $marker );

// A field past the excerpt of the form's markup a fallback carries.
$late = str_replace( '<div class="field">', '<p>' . str_repeat( 'Tell us about the site. ', 200 ) . '</p><div class="field">', $fixture );
$long = $seed( $late );
$checks['a frame late in a long form moves around its control'] = 1 === preg_match( '/<label[^>]*>Country\*<\/label>\s*(?:' . $element( 'slot' ) . ')?' . $element( 'pill' ) . $element( 'entry' ) . '/', $long['front'] ) && ! str_contains( $long['front'], $marker );

// Frames that keep their place.
$negatives = array(
	'a second control'     => str_replace( '<span class="trail">', '<input name="region" type="text"><span class="trail">', $fixture ),
	'visible copy'         => str_replace( '<span class="trail">', '<p>Pick 2</p><span class="trail">', $fixture ),
	'the caption'          => str_replace( array( '<div class="caption"><label class="caption-text" for="country">Country<span>*</span></label></div>', '<div class="entry">' ), array( '', '<label class="caption-text" for="country">Country</label><div class="entry">' ), $fixture ),
	'copy late in a long form' => str_replace( '<span class="trail">', '<p>Pick 2</p><span class="trail">', $late ),
	'a visible option list' => str_replace( '<div hidden ', '<div ', $fixture ),
);
foreach ( $negatives as $label => $html ) {
	$kept = $seed( $html );
	$checks[ 'a frame holding ' . $label . ' keeps its place' ] = $html !== $fixture && ! str_contains( $kept['markup'], $marker ) && ! str_contains( $kept['editor'], '-destination-frame' )
		&& 1 === preg_match( '/' . $element( 'pill' ) . $element( 'entry' ) . '\s*<div style="" class=\'[^\']*grunion-field-wrap/', $kept['front'] );
}

$failures = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
foreach ( $checks as $label => $ok ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
}
if ( $failures ) {
	echo "\n--- front ---\n" . $front . "\n--- editor ---\n" . $form['editor'] . "\n";
	exit( 1 );
}
echo "form listbox control frame passed\n";
