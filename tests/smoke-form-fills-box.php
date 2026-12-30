<?php
/**
 * A form can fill the height of the box around it, and let its choices grow
 * into the free space. The provider puts its own elements between that box, the
 * form's group and the choices: each of them hands the height on. A form of its
 * content's height keeps the provider's own layout.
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

$seed  = static function ( string $html ): array {
	$result      = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray();
	$plan        = $result['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
	return Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) ) )['forms'][0];
};
$html    = (string) file_get_contents( __DIR__ . '/fixtures/form-fills-box.html' );
$slot    = $seed( $html );
$whole   = $seed( str_replace( array( '<div class="backdrop"><div class="paint"></div></div>', '<footer>' ), array( '', '<p>We never share your name.</p><footer>' ), $html ) );
$content = $seed( str_replace( array( '<div class="backdrop"><div class="paint"></div></div>', '<footer>', ' min-height: 100%;', ' height: 100%;' ), array( '', '<p>We never share your name.</p><footer>', '', '' ), $html ) );

/** Every declaration a sheet states for the selectors ending in one hook. */
$rules = static function ( array $row, string $surface, string $hook ): string {
	preg_match_all( '/([^{}\n]+)\{([^{}]*)\}/', (string) $row['provider_layout_overlay_css'][ $surface ], $found, PREG_SET_ORDER );
	$found = array_filter( $found, static fn( array $rule ): bool => array() !== preg_grep( '/' . $hook . '$/', explode( ', ', $rule[1] ) ) );
	return str_replace( '!important', '', implode( ';', array_column( $found, 2 ) ) );
};
$column = static fn( string $css ): bool => str_contains( $css, 'display:flex' ) && str_contains( $css, 'flex-direction:column' );
$fills  = static fn( string $css ): bool => str_contains( $css, 'flex:1 1 auto' );

$form   = '\.jetpack-contact-form-container > form:not\(\.submission-success\)';
$body   = $form . ' > \.wp-block-jetpack-contact-form\.ssi-form-[a-z0-9-]+';
$checks = array(
	'the forms map'                                   => array( 'mapped', 'mapped', 'mapped' ) === array_column( array( $slot, $whole, $content ), 'status' ),
	'a form of its content height keeps its layout'   => '' === $rules( $content, 'css', $form ) && ! $fills( $rules( $content, 'css', '-wrap > \.jetpack-field-multiple__fieldset' ) ),
	'a form replaced whole takes its share of height' => str_contains( $rules( $whole, 'css', '\.jetpack-contact-form-container' ), 'min-height:100%' ),
	'no group stands in for the legend'               => ! str_contains( (string) $slot['block_markup'], '"className":"blocks-engine-css-owned-layout blocks-engine-css-owned-flow"' ),
	'the legend is as high as its text'               => str_contains( $rules( $slot, 'css', '__label-0' ), 'height:auto' ),
	'the legend keeps its distance to the choices'    => str_contains( $rules( $slot, 'css', '__label-0' ), 'padding-block-end:9px' ) && str_contains( $rules( $slot, 'css', '-wrap > \.jetpack-field-multiple__fieldset' ), 'padding-top:0' ),
);
foreach ( array( 'replaced wrapper' => $slot, 'whole form' => $whole ) as $name => $row ) {
	$checks[ "$name: the overlay is admitted" ]              = null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $row['provider_layout_overlay_css'] );
	$checks[ "$name: the container hands its height on" ]    = $column( $rules( $row, 'css', '\.jetpack-contact-form-container' ) );
	$checks[ "$name: the form hands its height on" ]         = $column( $rules( $row, 'css', $form ) ) && $fills( $rules( $row, 'css', $form ) );
	$checks[ "$name: the form body hands its height on" ]    = $column( $rules( $row, 'css', $body ) ) && $fills( $rules( $row, 'css', $body ) );
	$checks[ "$name: the form's group fills the body" ]      = $fills( $rules( $row, 'css', $body . ' > \.wp-block-group' ) );
	$checks[ "$name: the editor hands the height on" ]       = $column( $rules( $row, 'editor_css', ' > div\.jetpack-contact-form' ) ) && $fills( $rules( $row, 'editor_css', ' > div\.jetpack-contact-form > \.wp-block-group' ) );
	$checks[ "$name: the field hands its height on" ]        = $column( $rules( $row, 'css', '__field-0-wrap' ) ) && $column( $rules( $row, 'css', '-wrap > \.jetpack-field-multiple__fieldset' ) ) && $column( $rules( $row, 'editor_css', '__field-0\.jetpack-field-multiple' ) );
	foreach ( array( 'css', 'editor_css' ) as $surface ) {
		$checks[ "$name, $surface: the choices' row is a column" ] = $column( $rules( $row, $surface, '-destination-row' ) );
		$checks[ "$name, $surface: the choices fill the field" ]   = $fills( $rules( $row, $surface, '__wrapper-\d+' ) );
		$checks[ "$name, $surface: a choice centers its text" ]    = str_contains( $rules( $row, $surface, '__option-1' ), 'display:flex' ) && str_contains( $rules( $row, $surface, '__option-1' ), 'align-items:center' ) && ! str_contains( $rules( $row, $surface, '__option-1' ), 'display:block' );
	}
}
foreach ( $checks as $name => $ok ) {
	if ( ! $ok ) {
		fwrite( STDERR, 'FAIL: ' . $name . "\n" );
	}
}
echo in_array( false, $checks, true ) ? '' : "smoke-form-fills-box: passed\n";
exit( in_array( false, $checks, true ) ? 1 : 0 );
