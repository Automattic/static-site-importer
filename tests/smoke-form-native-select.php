<?php
/** Regression for #2294: source-owned select appearance suppresses provider chrome. */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$fixture = (string) file_get_contents( __DIR__ . '/fixtures/native-select-form.html' );
$seed    = static function ( string $html ): array {
	$result      = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray();
	$plan        = $result['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$validated   = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan ) ) );
	return array( $validated, Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $validated['forms'] ) )['forms'][0] );
};
list( $validated, $row ) = $seed( $fixture );
$overlay                 = $row['provider_layout_overlay_css']['css'];
$checks      = array(
	'fixture maps' => 'mapped' === $row['status'] && empty( $validated['errors'] ),
	'overlay restores native appearance' => (bool) preg_match( '/\.ssi-form__[a-z][a-z0-9-]*_[0-9]+__(?:field|submit|control|label)-[0-9]+ select\{[^}]*appearance:auto!important/', $overlay ),
	// The native chevron replaces the provider's, so exactly one shows.
	'one scoped provider chevron reset' => 1 === preg_match_all( '/\.(ssi-form-[a-z][a-z0-9-]*--[0-9]+)\.\1 \.ssi-form__[a-z][a-z0-9-]*_[0-9]+__(?:field|submit|control|label)-[0-9]+ \.jetpack-field-dropdown__icon\{display:none\}/', $overlay ),
	// Jetpack repeats the select's classes on the box around it, so a class
	// margin would space the field twice.
	'select box adds no margin' => (bool) preg_match( '/__control-1\{[^}]*margin:0!important/', $overlay ),
	'overlay validates' => null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $row['provider_layout_overlay_css'] ),
);
// A select that hides its native arrow and paints its own keeps it, however
// the source encodes the SVG. An SVG that can run script is never painted.
$arrow = '<svg xmlns="http://www.w3.org/2000/svg" height="6" width="10"><path fill="rgba(0,0,0,.24)" d="M0 0h10L5 6z"/></svg>';
$cases = array(
	'base64 arrow'  => array( 'url(data:image/svg+xml;base64,' . base64_encode( $arrow ) . ')', true ),
	'encoded arrow' => array( 'url("data:image/svg+xml;charset=utf-8,' . rawurlencode( $arrow ) . '")', true ),
	'plain arrow'   => array( "url('data:image/svg+xml," . str_replace( '#', '%23', $arrow ) . "')", true ),
	'script arrow'  => array( 'url(data:image/svg+xml;base64,' . base64_encode( str_replace( '<path', '<script>alert(1)</script><path', $arrow ) ) . ')', false ),
);
foreach ( $cases as $name => list( $image, $painted ) ) {
	$styled  = str_replace( 'appearance:auto;', 'appearance:none; background-image:' . $image . '; background-repeat:no-repeat;', $fixture );
	$styled  = $seed( $styled )[1]['provider_layout_overlay_css'];
	$matched = str_contains( $styled['css'], 'background-image:url("data:image/svg+xml,' . rawurlencode( $arrow ) . '")!important' );

	$checks[ $name . ( $painted ? ' is painted' : ' is left out' ) ] = $painted ? $matched : ! str_contains( $styled['css'], 'url(' );
	$checks[ $name . ' overlay validates' ] = null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $styled );
}
// A select's own arrow, whatever paints it, replaces the provider's chevron on
// the page and on the editor's dropdown toggle. Where the select paints none,
// or only fills its box, the provider's chevron stays.
$chevron_reset = '/\.ssi-form__[a-z][a-z0-9-]*_[0-9]+__control-1 \.jetpack-field-dropdown__icon\{display:none\}/';
$gradients     = 'linear-gradient(45deg,transparent 50%,#456 50%) right 16px center/5px 5px no-repeat,linear-gradient(135deg,#456 50%,transparent 50%) right 11px center/5px 5px no-repeat,#fff';
$cases         = array(
	'gradient arrow'        => array( 'appearance:none; background:' . $gradients . ';', 1, 1 ),
	'image arrow'           => array( 'appearance:none; background-image:url("data:image/svg+xml,' . rawurlencode( $arrow ) . '"); background-repeat:no-repeat;', 1, 1 ),
	'unsafe image arrow'    => array( 'appearance:none; background-image:' . $cases['script arrow'][0] . '; background-repeat:no-repeat;', 0, 0 ),
	'native arrow'          => array( 'appearance:auto;', 1, 0 ),
	'native arrow and icon' => array( 'appearance:auto; background:' . $gradients . ';', 1, 0 ),
	'no arrow'              => array( 'appearance:none; background:#fff;', 0, 0 ),
	'gradient fill'         => array( 'appearance:none; background:linear-gradient(#fff,#eee);', 0, 0 ),
);
foreach ( $cases as $name => list( $style, $front, $editor ) ) {
	$styled = $seed( str_replace( 'appearance:auto;', $style, $fixture ) )[1]['provider_layout_overlay_css'];

	$checks[ $name . ' on the page' ]      = $front === preg_match_all( $chevron_reset, $styled['css'] );
	$checks[ $name . ' in the editor' ]    = $editor === preg_match_all( $chevron_reset, $styled['editor_css'] );
	$checks[ $name . ' overlay validates' ] = null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $styled );
}
// A select keeps a normal line height only while it has its native look. The
// editor's toggle is not a select, so it follows the same rule.
foreach ( array( 'auto' => true, 'none' => false ) as $appearance => $normal ) {
	$css = $seed( str_replace( 'appearance:auto;', 'appearance:' . $appearance . '; line-height:24px;', $fixture ) )[1]['provider_layout_overlay_css']['editor_css'];

	$checks[ 'appearance:' . $appearance . ' toggle states the source line height' ] = str_contains( $css, 'line-height:24px!important' );
	$checks[ 'appearance:' . $appearance . ' toggle line height' ]                   = $normal === str_contains( $css, '{line-height:normal!important}' );
}
// A flex or grid select fills its field: Jetpack's box around it holds one
// child, which the source's own display would shrink to the longest option.
foreach ( array( 'flex' => 'block', 'inline-flex' => 'inline-block', 'grid' => 'block' ) as $display => $box ) {
	$css = $seed( str_replace( 'appearance:auto;', 'appearance:auto; display:' . $display . ';', $fixture ) )[1]['provider_layout_overlay_css']['css'];
	preg_match( '/__control-1\{([^}]*)\}/', $css, $match );
	$checks[ $display . ' select box is ' . $box ] = 1 === preg_match( '/display:' . $box . '(?:!important)?(?:;|$)/', $match[1] ?? '' );
}
// The editor draws a dropdown field as an inline box: at the auto width its
// source item gives it, it has to be a full line, as it is on the page.
$sized = $seed( $fixture )[1]['provider_layout_overlay_css'];

$checks['dropdown field fills its line in the editor'] = 1 === preg_match( '/__field-1\{display:flex\}/', $sized['editor_css'] );
$checks['dropdown field keeps its display on the page'] = 1 !== preg_match( '/__field-1-wrap\{[^}]*display:flex/', $sized['css'] );
if ( in_array( '--json', $argv, true ) ) {
	echo json_encode( array( 'overlay' => $overlay, 'markup' => $row['block_markup'] ) );
	exit;
}
$failures = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
foreach ( $failures as $failure ) {
	fwrite( STDERR, 'FAIL: ' . $failure . "\n" );
}
echo count( $checks ) . ' checks, ' . count( $failures ) . " failures\n";
exit( empty( $failures ) ? 0 : 1 );
