<?php
/** Controls and choices the source disables stay disabled on the provider form (#4582). */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once dirname( __DIR__ ) . '/includes/integrations/jetpack/class-static-site-importer-provider-form-runtime.php';
require_once __DIR__ . '/fixtures/form-jetpack-render.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$source = '<form>'
	. '<label for="n">Name</label><input id="n" name="n" required>'
	. '<label for="c">Code</label><input id="c" name="c" disabled required>'
	. '<label for="t">Note</label><textarea id="t" name="t" disabled></textarea>'
	. '<label for="size">Size</label><select id="size" name="size"><option value="s">Small</option><option value="m" disabled>Medium (sold out)</option><option value="l">Large</option></select>'
	. '<label for="plan">Plan</label><select id="plan" name="plan" disabled><option value="a">Basic</option><option value="b">Plus</option></select>'
	. '<label><input type="checkbox" name="gift" disabled> Gift wrap</label>'
	. '<fieldset><legend>Pickup</legend><label><input type="radio" name="p" value="1"> Monday</label><label><input type="radio" name="p" value="2" disabled> Tuesday</label></fieldset>'
	. '<button type="submit">Send</button></form>';
$plan   = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => '<!doctype html><html><body><main>' . $source . '</main></body></html>' ) ) )->toArray()['source_reports']['wordpress_site_plan'];
$forms  = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
$valid  = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $forms['payload']['entities'], $plan ) ) );
$row    = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $valid['forms'] ) )['forms'][0];

$html     = ssi_role_box_render_form( ssi_role_box_parse_blocks( $row['block_markup'] )[0] ?? array() );
$document = new DOMDocument();
$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
$xpath    = new DOMXPath( $document );
$disabled = array();
foreach ( $xpath->query( '//input[not(@type="hidden")]|//textarea|//select|//option[@value!=""]' ) as $control ) {
	$disabled[] = $control->nodeName . ':' . ( $control->getAttribute( 'value' ) ?: $control->getAttribute( 'type' ) ) . ( $control->hasAttribute( 'disabled' ) ? ' off' : '' ) . ( $control->hasAttribute( 'required' ) ? ' required' : '' );
}
$expected = array( 'input:text required', 'input:text off', 'textarea: off', 'select:', 'option:s', 'option:m off', 'option:l', 'select: off', 'option:a', 'option:b', 'input:Yes off', 'input:Monday', 'input:Tuesday off' );
if ( $expected !== $disabled ) {
	fwrite( STDERR, "FAIL: disabled controls differ\n" . json_encode( array( 'expected' => $expected, 'actual' => $disabled ), JSON_PRETTY_PRINT ) . "\n" . substr( $row['block_markup'], 0, 3000 ) . "\n" );
	exit( 1 );
}
echo "PASS: disabled form controls\n";
