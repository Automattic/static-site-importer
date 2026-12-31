<?php
/**
 * A caption keeps the font smoothing of its source text, and a text area the
 * source keeps from being resized shows no resize handle.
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

$html = '<!doctype html><html><head><title>Note</title><style>.reset{all:initial}.copy{margin:0;color:#ffffff;-webkit-font-smoothing:antialiased;-moz-osx-font-smoothing:grayscale}form{background:#333333}</style></head><body><main>'
	. '<form method="post"><label for="note"><div class="reset"><p class="copy">Note</p></div></label><textarea id="note" name="note" style="padding:4px;resize:none"></textarea>'
	. '<button type="submit"><div class="reset"><p class="copy">Send</p></div></button></form></main></body></html>';

$plan        = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray()['source_reports']['wordpress_site_plan'];
$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
$validated   = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan ) ) );
// An engine that predates these facts gets them stated here, as the producer reports them.
$smoothing = array( '_webkit_font_smoothing' => 'antialiased', '_moz_osx_font_smoothing' => 'grayscale' );
foreach ( $validated['forms'][0]['presentation_graph']['controls'] ?? array() as $offset => $row ) {
	$text = isset( $row['label'] ) ? 'label' : 'control';
	$validated['forms'][0]['presentation_graph']['controls'][ $offset ][ $text ]['styles'] += $smoothing;
	if ( 'label' === $text ) {
		$validated['forms'][0]['presentation_graph']['controls'][ $offset ]['control']['styles'] += array( 'resize' => 'none' );
	}
}
$form = Static_Site_Importer_Form_Seeder::seed( $validated )['forms'][0] ?? array();
$css  = (string) ( $form['provider_layout_overlay_css']['css'] ?? '' );
$says = static fn( string $target, string $declaration ): bool => 1 === preg_match( '/' . $target . '[^{},]*\{[^{}]*(?<![a-z-])' . $declaration . '(?:!important)?[;}]/', $css );

$checks = array(
	'the form maps'                           => 'mapped' === ( $form['status'] ?? null ),
	'the overlay is admitted'                 => null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $form['provider_layout_overlay_css'] ?? array() ),
	'the caption keeps its smoothing'         => $says( '__label-0', '-webkit-font-smoothing:antialiased' ) && $says( '__label-0', '-moz-osx-font-smoothing:grayscale' ),
	'the button text keeps its smoothing'     => $says( 'wp-block-button__link', '-webkit-font-smoothing:antialiased' ),
	'the text area shows no resize handle'    => $says( '__control-0', 'resize:none' ),
);
foreach ( array_keys( $checks, false, true ) as $name ) {
	fwrite( STDERR, 'FAIL: ' . $name . "\n" );
}
echo in_array( false, $checks, true ) ? '' : "smoke-form-text-smoothing-and-resize: passed\n";
exit( in_array( false, $checks, true ) ? 1 : 0 );
