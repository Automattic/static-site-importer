<?php
/**
 * A rating can draw each choice as a picture and keep its text for assistive
 * technology only. The provider options draw the same pictures, keep the text
 * as their names, and mark the chosen one. Pictures too large for the form's
 * bounded stylesheet are left out, and the choices show their text. The editor
 * shows the text in the picture's colour, which reads on the choice's box.
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( $wp_root );
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$seed = static function ( int $points, bool $text_hidden = true, string $second_paint = '' ): array {
	$choices = '';
	for ( $i = 1; $i <= 5; $i++ ) {
		// Every picture differs, as the faces of a rating do.
		$path = 'M' . $i . ' 2';
		for ( $point = 0; $point < $points; $point++ ) {
			$path .= 'l' . ( ( $point * 7 + $i ) % 10 ) . ' ' . ( $point % 10 );
		}
		$choices .= '<label class="face" for="r' . $i . '"><span class="unseen">Rating ' . $i . '</span><input class="unseen" type="radio" id="r' . $i . '" name="rating" value="' . $i . '">'
			. '<div class="picture"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="34" height="34"><path fill="#ffffff" d="' . $path . 'z"/>' . $second_paint . '</svg></div></label>';
	}
	$html = '<!doctype html><html><head><title>Rate</title><style>.unseen{position:absolute;width:1px;height:1px;margin:0;padding:0;border:0;overflow:hidden;clip-path:inset(50%)}'
		. '.picture{width:34px;height:34px}.faces{display:grid;grid-template-columns:repeat(5,1fr)}.face{display:flex;background-color:#333333}</style></head><body><main><form method="post"><fieldset><legend>How was it?</legend>'
		. '<div class="faces">' . $choices . '</div></fieldset><label for="n">Notes</label><textarea id="n" name="n"></textarea><button>Send</button></form></main></body></html>';

	$plan        = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray()['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
	// An engine that predates the fact gets it stated here, as the producer reports it.
	for ( $index = 0; $index < 5; $index++ ) {
		unset( $entities[0]['controls'][ $index ]['choice_text_visible'] );
		if ( $text_hidden ) {
			$entities[0]['controls'][ $index ]['choice_text_visible'] = false;
		}
	}
	return Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) ) )['forms'][0];
};
$css      = static fn( array $row, string $surface = 'css' ): string => (string) ( $row['provider_layout_overlay_css'][ $surface ] ?? '' );
$pictures = static fn( string $sheet ): int => substr_count( $sheet, 'data:image/svg+xml' );
$no_text  = static fn( string $sheet ): bool => 1 === preg_match( '/__option-0[^{}]*\{font-size:0!important\}/', $sheet );

$row   = $seed( 60 );
$shown = $seed( 60, false );
$large = $seed( 600 );
$mixed = $seed( 60, true, '<path fill="#ff0000" d="M1 1h2v2z"/>' );

// The colour each saved option block states, as a literal or a palette slug.
$colors = static function ( array $row ): array {
	preg_match_all( '/<!-- wp:jetpack\/option (\{.*?\}) \/?-->/s', $row['block_markup'], $options );
	return array_values( array_unique( array_map(
		static function ( string $json ): ?string {
			$attrs = json_decode( $json, true );
			return $attrs['style']['color']['text'] ?? $attrs['textColor'] ?? null;
		},
		$options[1]
	) ) );
};

$checks = array(
	'the form maps'                                       => 'mapped' === $row['status'],
	'the overlay is admitted'                             => null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $row['provider_layout_overlay_css'] ),
	'each option draws its picture once'                  => 5 === $pictures( $css( $row ) ) && 5 === $pictures( $css( $row, 'editor_css' ) ),
	'the text the source hides is not drawn'              => $no_text( $css( $row ) ),
	'the text stays the name of the option'               => str_contains( $row['block_markup'], '"label":"Rating 1"' ),
	'the editor shows the text'                           => ! $no_text( $css( $row, 'editor_css' ) ) && 1 === preg_match( '/__option-0[^{}]*\{font-size:inherit!important\}/', $css( $row, 'editor_css' ) ),
	'the option text takes the colour of its picture'     => array( '#ffffff' ) === $colors( $row ),
	'text the source shows keeps its own colour'          => array( null ) === $colors( $shown ),
	'a picture in several colours names none'             => array( null ) === $colors( $mixed ),
	'the chosen option is marked'                         => 1 === preg_match( '/__option-0:has\(> input:checked\)[^{}]*\{box-shadow:inset/', $css( $row ) ),
	'choosing does not paint over the picture'            => ! str_contains( $css( $row ), 'background:currentcolor' ),
	'text the source shows beside its picture stays'      => 5 === $pictures( $css( $shown ) ) && ! $no_text( $css( $shown ) ),
	'a form keeps its fields when its pictures are large' => 'mapped' === $large['status'] && 0 === $pictures( $css( $large ) ) && ! $no_text( $css( $large ) ),
);
foreach ( $checks as $name => $ok ) {
	if ( ! $ok ) {
		fwrite( STDERR, 'FAIL: ' . $name . "\n" );
	}
}
echo in_array( false, $checks, true ) ? '' : "smoke-form-picture-choices: passed\n";
exit( in_array( false, $checks, true ) ? 1 : 0 );
