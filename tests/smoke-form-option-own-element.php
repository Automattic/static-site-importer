<?php
/**
 * A source can hold each choice of a grid in an element of its own that cuts
 * off what the choice draws. The provider prints the choices without one: the
 * page gives each choice that element back, and the blocks stay as they are.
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


$css  = '.days{display:grid;grid-template-columns:1fr 1fr;gap:8px;border:0}.cell{display:flex;overflow:hidden}.pill{display:flex;width:100%;padding:8px;border:1px solid #a63;border-radius:20px;background:#edc}.pill input{position:absolute;width:1px;height:1px;margin:-1px;opacity:0}';
$form = static function ( callable $choice, string $row = 'grid' ) use ( $css ): array {
	$choices = implode( '', array_map( $choice, array( 'Monday', 'Tuesday', 'Friday' ) ) );
	$html    = '<!doctype html><html><head><title>Visit</title><style>' . str_replace( 'display:grid', 'display:' . $row, $css ) . '</style></head><body><main><form action="/send" method="post"><label for="name">Name</label><input id="name" name="name"><p id="days-caption">Days</p><fieldset aria-labelledby="days-caption"><div class="days">' . $choices . '</div></fieldset><button type="submit">Send</button></form></main></body></html>';
	$plan    = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray()['source_reports']['wordpress_site_plan'];
	$forms   = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	return Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $forms['payload']['entities'], $plan ) ) ) )['forms'][0];
};
$held   = static fn( string $day ): string => '<div class="cell">' . '<label class="pill"><input type="checkbox" name="' . $day . '"><span>' . $day . '</span></label></div>';
$bare   = static fn( string $day ): string => '<label class="pill"><input type="checkbox" name="' . $day . '"><span>' . $day . '</span></label>';
$listed = static function ( array $row ): string {
	return preg_match( '/<!-- wp:jetpack\/options (\{.*?\}) -->/', (string) $row['block_markup'], $match ) ? (string) ( json_decode( $match[1], true )['className'] ?? '' ) : 'no option list';
};
$row    = $form( $held );
$print  = static fn( string $classes ): string => Static_Site_Importer_Provider_Form_Runtime_V1::project_wrapper_classes( '<div class="grunion-field-checkbox-multiple-wrap"><fieldset><div class="grunion-checkbox-multiple-options ' . $classes . '"><label class="a"><input type="checkbox"> <span>Monday</span></label><label class="b"><input type="checkbox"> <span>Tuesday</span></label></div></fieldset></div>' );
$page   = $print( $listed( $row ) );
$checks = array(
	'the form maps to native choices'            => 'mapped' === $row['status'] && 3 === substr_count( (string) $row['block_markup'], '<!-- wp:jetpack/option ' ),
	'the list names the element once'            => 1 === substr_count( (string) preg_replace( '/<!--.*?-->/s', '', (string) $row['block_markup'] ), 'ssi-option-box--' ) && 1 === preg_match( '/(?:^| )ssi-option-box--cell$/', $listed( $row ) ),
	'the page puts each choice in its element'   => str_contains( $page, '<div class="cell"><label class="a"><input type="checkbox"> <span>Monday</span></label></div><div class="cell"><label class="b">' ) && 2 === substr_count( $page, '<div class="cell">' ),
	'no marker reaches the page'                 => ! str_contains( $page, 'ssi-option-box--' ),
	'the element does not cut off the focus ring' => 1 === preg_match( '/:has\(> input:focus-visible\)[^{}]*\{[^}]*outline-offset:-2px/', (string) $row['provider_layout_overlay_css']['css'] ),
	'the overlay is admitted'                    => null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $row['provider_layout_overlay_css'] ),
	'a choice held by nothing stays so'          => ! str_contains( $listed( $form( $bare ) ), 'ssi-option-box--' ),
	'the item of a flex row is the option itself' => ! str_contains( $listed( $form( $held, 'flex' ) ), 'ssi-option-box--' ),
	'other lists are printed as they are'        => ! str_contains( $print( 'plain' ), '<div class=""' ) && str_contains( $print( 'plain' ), 'plain"><label class="a">' ),
);
foreach ( $checks as $name => $ok ) {
	if ( ! $ok ) {
		fwrite( STDERR, 'FAIL: ' . $name . "\n" );
	}
}
echo in_array( false, $checks, true ) ? $listed( $row ) . "\n" . $page . "\n" : "smoke-form-option-own-element: passed\n";
exit( in_array( false, $checks, true ) ? 1 : 0 );
