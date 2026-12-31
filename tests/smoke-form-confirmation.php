<?php
/**
 * After a visitor sends a form, the provider's confirmation takes its place. It
 * shows in the form's own text colour, font and size, over the background the
 * source paints with a positioned box, and the provider's scroll to it runs.
 *
 * `--json` prints the stylesheet and the rendered container for
 * form-confirmation.test.mjs.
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

$seed = static function ( string $html ): array {
	$result      = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray();
	$plan        = $result['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
	return Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) ) )['forms'][0];
};
$source = (string) file_get_contents( __DIR__ . '/fixtures/form-confirmation.html' );
$form   = $seed( $source );
$css    = (string) $form['provider_layout_overlay_css']['css'];
preg_match( '/ssi-form-[a-z][a-z0-9-]*--[0-9]+/', $css, $scope );

// Jetpack's container for a sent form: the confirmation, then the form it hides.
$answer    = static fn( string $label ): string => '<div class="jetpack_forms_contact-form-success-summary"><div class="field-name-wrapper"><div class="field-type-icon"></div><div class="field-name">' . $label . ':</div></div><div class="field-value">Answer</div></div>';
$container = Static_Site_Importer_Provider_Form_Runtime_V1::project_form_container_scope(
	'<div class="jetpack-contact-form-container" data-wp-watch--scroll-to-wrapper="callbacks.scrollToWrapper">'
	. '<div class="contact-form-submission submission-success"><p class="go-back-message"><a class="link" href="#">Back</a></p><h4>Your message has been sent</h4>' . $answer( 'Name' ) . $answer( 'Note' ) . '</div>'
	. '<form class="contact-form jetpack-contact-form__form submission-success"><div class="wp-block-jetpack-contact-form ' . $scope[0] . '"></div></form></div>'
);
if ( in_array( '--json', $argv, true ) ) {
	echo json_encode( array( 'css' => $css, 'container' => $container ) );
	exit( 0 );
}

$sent      = '.' . $scope[0] . '.jetpack-contact-form-container .contact-form-submission';
$unlabeled = $seed( (string) preg_replace( '/<label.*?<\/label>/', '', $source ) );
$checks    = array(
	'the overlay is admitted'                          => null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $form['provider_layout_overlay_css'] ),
	'the confirmation takes the label look'            => str_contains( $css, $sent . '{position:relative;color:#ffffff;font-family:Verdana, sans-serif;margin-bottom:0;font-size:max(13px,15px)}' ),
	'the scroll directive has the name WordPress reads' => str_contains( $container, 'data-wp-watch---scroll-to-wrapper="callbacks.scrollToWrapper"' ) && ! str_contains( $container, 'data-wp-watch--scroll-to-wrapper' ),
	'without labels the provider keeps its text'       => str_contains( (string) $unlabeled['provider_layout_overlay_css']['css'], $sent . '{position:relative}' ) && null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $unlabeled['provider_layout_overlay_css'] ),
);
foreach ( $checks as $name => $ok ) {
	if ( ! $ok ) {
		fwrite( STDERR, 'FAIL: ' . $name . "\n" );
	}
}
echo in_array( false, $checks, true ) ? '' : "smoke-form-confirmation: passed\n";
exit( in_array( false, $checks, true ) ? 1 : 0 );
