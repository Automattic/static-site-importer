<?php
/**
 * Regression for #3610: a font shorthand reset must not discard the submit
 * link's carried line-height.
 *
 * @package StaticSiteImporter
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- Standalone CLI fixture I/O.
require_once __DIR__ . '/fixtures/core-html-api.php';
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$result      = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'index.html',
		'files'      => array( 'index.html' => file_get_contents( __DIR__ . '/fixtures/submit-font-line-height.html' ) ),
	)
)->toArray();
$plan        = $result['source_reports']['wordpress_site_plan'];
$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
$validated   = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan ) ) );
$row         = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $validated['forms'] ) )['forms'][0];
$overlay     = $row['provider_layout_overlay_css']['css'];
$font_guard  = '> \.wp-block-button__link:not\(\[style\*="font"\]\):not\(\.has-custom-font-size\):not\(\[class\*="-font-size"\]\)';
if ( in_array( '--css', $argv, true ) ) {
	echo $overlay;
	exit;
}
$checks = array(
	'fixture maps'                         => 'mapped' === $row['status'] && empty( $validated['errors'] ),
	'line-height follows the font reset'   => (bool) preg_match( '/' . $font_guard . '\{(?:[^}]*;)?font:inherit!important;(?:[^}]*;)?line-height:1\.45!important/', $overlay ),
	'no unguarded line-height on the link' => ! preg_match( '/> \.wp-block-button__link\{[^}]*line-height:/', $overlay ),
);
$failures = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
foreach ( $failures as $failure ) {
	fwrite( STDERR, 'FAIL: ' . $failure . "\n" );
}
echo count( $checks ) . ' checks, ' . count( $failures ) . " failures\n";
exit( empty( $failures ) ? 0 : 1 );
