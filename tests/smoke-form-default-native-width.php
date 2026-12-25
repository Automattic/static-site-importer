<?php
/** A field with no width, size or cols keeps the browser's own width, unless its flex or grid parent can stretch it. */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$row = '<div class="row"><label for="n">Name</label><br><input id="n" name="n"></div>';
// Per case: the source CSS, the row around the field, and whether the field is released to its native width.
$cases = array(
	'flow row'               => array( '', $row, true ),
	'phone field'            => array( '', str_replace( 'id="n"', 'id="n" type="tel"', $row ), true ),
	'flex row'               => array( '.row{display:flex}', $row, false ),
	'column flex row'        => array( '.row{display:flex;flex-direction:column}', $row, false ),
	'grid row'               => array( '.row{display:grid}', $row, false ),
	'grid row on phones'     => array( '@media (max-width:600px){.row{display:grid}}', $row, false ),
	'column flex form'       => array( 'form{display:flex;flex-direction:column}', '<input name="n">', false ),
	'authored width'         => array( 'input[name=n]{width:240px}', $row, false ),
);
$failures = array();
foreach ( $cases as $name => list( $css, $field, $native ) ) {
	$html        = '<!doctype html><html><head><style>input{color:red}' . $css . '</style></head><body><main><form action="/a" method="post">' . $field . '<p><button>Send</button></p></form></main></body></html>';
	$plan        = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray()['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
	$seeded      = Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) ) )['forms'][0];
	$released    = 1 === preg_match( '/__control-0(?:--primary-destination-primary)?\{[^}]*\bwidth:auto/', $seeded['provider_layout_overlay_css']['css'] ?? '' );
	// The line break that puts the label above the field is not carried, so the label takes its own line
	// beside any field narrower than the row.
	$own_line    = 1 === preg_match( '/__label-0\{[^}]*\bdisplay:block/', $seeded['provider_layout_overlay_css']['css'] ?? '' );
	// A phone field is a provider composite, whose own padding and border must also give way.
	if ( 'phone field' === $name && 1 !== preg_match( '/--primary-destination-primary\{[^}]*padding:revert!important;border:revert!important/', $seeded['provider_layout_overlay_css']['css'] ) ) {
		$failures[] = $name . ': keeps the provider padding or border';
	}
	if ( 'mapped' !== $seeded['status'] || $released !== $native || $own_line !== ( $native || 'authored width' === $name ) ) {
		$failures[] = $name . ': status ' . $seeded['status'] . ', native width ' . var_export( $released, true ) . ', label on its own line ' . var_export( $own_line, true );
	}
}
foreach ( $failures as $failure ) {
	fwrite( STDERR, 'FAIL: ' . $failure . "\n" );
}
echo count( $cases ) . ' cases, ' . count( $failures ) . " failures\n";
exit( empty( $failures ) ? 0 : 1 );
