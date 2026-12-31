<?php
/**
 * A source can paint a box around each radio and its text, and repaint it at
 * another width. The provider field stands for the whole group, so that box is
 * the provider option's: it neither declines the form nor frames the group.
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

$result      = ( new ArtifactCompiler() )->compile( array(
	'entrypoint' => 'index.html',
	'files'      => array( 'index.html' => file_get_contents( __DIR__ . '/fixtures/form-radio-option-box.html' ) ),
) )->toArray();
$plan        = $result['source_reports']['wordpress_site_plan'];
$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
$entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
$validated   = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) );
$row         = Static_Site_Importer_Form_Seeder::seed( $validated )['forms'][0];
$markup      = (string) $row['block_markup'];
$overlay     = $row['provider_layout_overlay_css'];

/** Every declaration a sheet states for one option, optionally inside the phone query. */
$option = static function ( string $sheet, int $index, bool $phone ): string {
	$sheet = preg_replace_callback( '/@media [^{]*\{((?:[^{}]*\{[^{}]*\})*)\s*\}/', static function ( array $media ) use ( &$conditional ): string {
		$conditional .= $media[1];
		return '';
	}, $sheet );
	preg_match_all( '/[^{}]*__option-' . $index . '(?=[,{])[^{}]*\{([^{}]*)\}/', $phone ? (string) $conditional : (string) $sheet, $found );
	return implode( ';', $found[1] );
};

$checks = array(
	'the form maps'                           => 'mapped' === $row['status'],
	'no box is left without a destination'    => ! str_contains( (string) wp_json_encode( $row['computed_layout_receipt']['losses'] ?? array() ), 'provider_structure_mismatch' ) && ! str_contains( (string) wp_json_encode( $row['computed_layout_receipt']['losses'] ?? array() ), 'control_container_unsupported' ),
	'both groups are radio fields'            => 2 === substr_count( $markup, '<!-- wp:jetpack/field-radio ' ) && 4 === substr_count( $markup, '<!-- wp:jetpack/option ' ),
	'the group is not inside its first box'   => ! preg_match( '/"className":"option[ "]/', $markup ),
	'a chosen option whose radio is hidden is marked' => 1 === preg_match( '/__option-0:has\(> input:checked\)[^{}]*\{box-shadow:inset/', (string) $overlay['css'] ) && 1 === preg_match( '/__option-0:has\(> input:focus-visible\)[^{}]*\{outline:/', (string) $overlay['css'] ),
	// The editor draws a field's class on the whole field, where `opacity:0` hides every choice.
	'a hidden radio does not hide its field in the editor' => ! preg_match( '/<!-- wp:jetpack\/field-radio [^>]*"className":"[^"]*\bhidden-radio\b/', $markup ),
	'a shown radio keeps its class'           => 1 === preg_match( '/<!-- wp:jetpack\/field-radio [^>]*"className":"[^"]*\bshown-radio\b/', $markup ),
	'a radio the source shows marks itself'   => ! str_contains( (string) $overlay['css'], '__option-2:has(' ),
	'the overlay is admitted'                 => null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $overlay ),
);
foreach ( array( 'css', 'editor_css' ) as $surface ) {
	$sheet = (string) ( $overlay[ $surface ] ?? '' );
	foreach ( array( 0, 1 ) as $index ) {
		$base = $option( $sheet, $index, false );
		$checks[ "$surface: option $index takes its box" ]            = str_contains( $base, 'background-color:#333333' ) && str_contains( $base, 'border-radius:8px' ) && str_contains( $base, 'padding:7px' );
		$checks[ "$surface: option $index takes its box on phones" ]  = str_contains( $option( $sheet, $index, true ), 'background-color:#444444' );
	}
	foreach ( array( 2, 3 ) as $index ) {
		$checks[ "$surface: option $index keeps its label's box" ]    = str_contains( $option( $sheet, $index, false ), 'background-color:#555555' ) && str_contains( $option( $sheet, $index, true ), 'background-color:#666666' );
	}
}
foreach ( $checks as $name => $ok ) {
	if ( ! $ok ) {
		fwrite( STDERR, 'FAIL: ' . $name . "\n" );
	}
}
echo in_array( false, $checks, true ) ? '' : "smoke-form-radio-option-box: passed\n";
exit( in_array( false, $checks, true ) ? 1 : 0 );
