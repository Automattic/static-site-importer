<?php
/** A wrapper's folded box keeps the control's own margin, on both surfaces. */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( $wp_root );
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once __DIR__ . '/fixtures/form-jetpack-render.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$seed = static function ( string $css, string $open, string $close = '</span>' ): array {
	$html = '<!doctype html><html><head><title>Contact</title><style>*{margin:0}input[type=text],textarea,select{display:block;width:100%;margin-bottom:20px}label{display:block;margin-bottom:15px}' . $css . '</style></head><body><main>
<form action="/contact" method="post">
<p><label>Your name<br>' . $open . '<input type="text" name="your-name" size="40">' . $close . '</label></p>
<p><label>Your message<br>' . $open . '<textarea name="msg" cols="40"></textarea>' . $close . '</label></p>
<p><label>Your topic<br>' . $open . '<select name="topic"><option>One</option><option>Two</option></select>' . $close . '</label></p>
<p><input type="submit" value="Send"></p></form></main></body></html>';
	$result      = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray();
	$plan        = $result['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
	$row         = Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) ) )['forms'][0];
	$dom         = new DOMDocument();
	@$dom->loadHTML( '<?xml encoding="utf-8" ?>' . ssi_role_box_render_form( ssi_role_box_parse_blocks( $row['block_markup'] )[0] ?? array() ) );
	return array( 'row' => $row, 'overlay' => $row['provider_layout_overlay_css'], 'xpath' => new DOMXPath( $dom ) );
};

// The margin-bottom that wins on an element with these classes. Every overlay
// rule for a node hook has the same specificity, so importance, then order,
// decide. `$tail` is what follows the hook (a dropdown's own `select`).
$winner = static function ( string $css, array $classes, string $tail = '', string $media = '' ): string {
	$won       = '';
	$important = false;
	preg_match_all( '/(?:@media ([^{]+)\{)?([^{}@]+)\{([^{}]*)\}/', (string) preg_replace( '~/\*.*?\*/~s', '', $css ), $rules, PREG_SET_ORDER );
	foreach ( $rules as $rule ) {
		if ( '' !== $rule[1] && $rule[1] !== $media ) {
			continue;
		}
		$matches = array_filter( explode( ', ', trim( $rule[2] ) ), static fn( string $selector ): bool => array() !== array_filter( $classes, static fn( string $class ): bool => str_ends_with( $selector, ' .' . $class . $tail ) ) );
		foreach ( array() === $matches ? array() : explode( ';', $rule[3] ) as $declaration ) {
			list( $property, $value ) = explode( ':', $declaration, 2 );
			$is_important             = str_ends_with( $value, '!important' );
			if ( $important && ! $is_important ) {
				continue;
			}
			$value = str_replace( '!important', '', $value );
			if ( 'margin' === $property ) {
				$sides = preg_split( '/\s+/', $value );
				$value = $sides[2] ?? $sides[0];
			} elseif ( 'margin-bottom' !== $property ) {
				continue;
			}
			$won       = $value;
			$important = $is_important;
		}
	}
	return $won;
};
$classes_of = static fn( ?DOMElement $element ): array => null === $element ? array() : preg_split( '/\s+/', trim( $element->getAttribute( 'class' ) ) );

$checks  = array();
// The bottom margins of the text input, textarea and select, and of the box
// around each of the first two, on the front end and in the editor.
$measure = static function ( array $form, string $media = '' ) use ( $winner, $classes_of ): array {
	$css    = $form['overlay']['css'];
	$editor = $form['overlay']['editor_css'];
	$found  = array();
	foreach ( array( '//input[@type="text"]', '//textarea' ) as $index => $query ) {
		$control = $form['xpath']->query( $query )->item( 0 );
		$box     = $control->parentNode;
		$found['control'][] = $winner( $css, $classes_of( $control ), '', $media );
		$found['box'][]     = str_contains( $box->getAttribute( 'class' ), '__control-' . $index . '--box-destination-box' ) ? $winner( $css, $classes_of( $box ), '', $media ) : 'no box';
		$found['editor'][]  = $winner( $editor, array( 'ssi-form__contact_1__control-' . $index ), '', $media );
	}
	$found['select']        = $winner( $css, array( 'ssi-form__contact_1__control-2' ), ' select', $media );
	$found['editor_select'] = $winner( $editor, array( 'ssi-form__contact_1__control-2' ), '', $media );
	return $found;
};
$expect = static fn( string $control, string $box, string $folded ): array => array(
	'control'       => array( $control, $control ),
	'box'           => array( $box, $box ),
	'editor'        => array( $folded, $folded ),
	'select'        => $folded,
	'editor_select' => $folded,
);
$assert = static function ( string $name, array $form, array $expected, string $media = '' ) use ( &$checks, $measure ): void {
	$actual                             = $measure( $form, $media );
	$checks[ $name . ': ' . json_encode( $actual ) ] = $expected === $actual;
	$checks[ $name . ' maps and its overlay is admitted' ] = 'mapped' === $form['row']['status'] && null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $form['overlay'] );
};

$assert( 'plain wrapper', $seed( '', '<span class="wrap">' ), $expect( '20px', '0', '20px' ) );

// The provider suffixes its shell's copies of the control classes with `-wrap`;
// a source class that ends that way is not one of those copies.
$suffixed = $seed( '', '<span class="field-control-wrap" data-name="a">' );
$assert( 'wrapper class ending in -wrap', $suffixed, $expect( '20px', '0', '20px' ) );
$checks['wrapper class ending in -wrap names the rendered box'] = 2 === $suffixed['xpath']->query( '//div[contains(concat(" ",@class," ")," field-control-wrap ")]/*[self::input or self::textarea]' )->length;
$checks['no marker or hook copy is rendered'] = 0 === $suffixed['xpath']->query( '//*[contains(@class,"ssi-source-box--") or contains(@class,"-destination-box-wrap")]' )->length;

$assert( 'wrapper with its own margin and no class', $seed( '', '<span id="w" style="display:block;margin-bottom:7px">' ), $expect( '20px', '7px', 'max(20px, 7px)' ) );
$assert( 'wrapper margin around a control without one', $seed( 'input[type=text],textarea,select{margin-bottom:0}.box{display:block;margin-bottom:12px}', '<span class="box">' ), $expect( '0', '12px', '12px' ) );
$assert( 'outer wrapper without a margin', $seed( '.box{display:block;margin-bottom:12px}input[type=text],textarea,select{margin-bottom:0}', '<span class="outer"><span class="box">', '</span></span>' ), $expect( '0', '12px', '12px' ) );

$responsive = $seed( 'input[type=text],textarea,select{margin-bottom:0}@media (max-width:600px){input[type=text],textarea,select{margin-bottom:9px}}', '<span class="wrap">' );
$assert( 'responsive control margin', $responsive, $expect( '9px', '0', '9px' ), '(max-width:600px)' );

$failures = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
foreach ( $failures as $failure ) {
	fwrite( STDERR, 'FAIL: ' . $failure . "\n" );
}
echo count( $checks ) . ' checks, ' . count( $failures ) . " failures\n";
exit( empty( $failures ) ? 0 : 1 );
