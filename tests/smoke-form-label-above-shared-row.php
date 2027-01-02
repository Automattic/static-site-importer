<?php
/**
 * A label above a row its field shares with a button stays above that row. The
 * provider field keeps the label as its name, without showing it a second time.
 * A label whose field has the row to itself stays the provider's.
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

$markup = static function ( string $row, bool $direct = false ): string {
	$html        = '<!doctype html><html><head><title>Areas</title><style>label{display:block;margin-bottom:6px}.row{display:flex;border:1px solid #999;padding:6px}.row input{flex:1;border:0;padding:8px}</style></head><body><main><form>'
		. ( $direct ? '' : '<input name="name" type="text" placeholder="Name"><div class="field">' )
		. '<label for="place">Town or postcode</label><div class="row">' . $row . '</div></form></main></body></html>';
	$plan        = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray()['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
	return Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) ) )['forms'][0]['block_markup'];
};

$input  = '<input id="place" name="place" type="text" placeholder="e.g. Clifton">';
$shared = $markup( $input . '<button type="submit">Check</button></div>' );
$alone  = $markup( $input . '</div></div><button type="submit">Check</button>' );
$hidden = '/wp:jetpack\/label \{[^}]*"label":"Town or postcode"[^}]*"metadata":\{"blockVisibility":false\}/';
$above  = strpos( $shared, '<label for="place"' );

$state        = '{"version":1,"kind":"input","type":"text","value":"","defaultValue":"","checked":false,"defaultChecked":false,"indeterminate":false}';
$icon         = '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="10" r="3"/></svg>';
$captured     = $markup( $icon . '<input id="place" type="text" required="" data-blocks-engine-capture-native-control-state=\'' . $state . '\'><button>Check ' . $icon . '</button>', true );
$caption      = strpos( $captured, '"blocksEngineLabelFor":"place"' );
$captured_row = strpos( $captured, '"className":"row ' );
$failed       = array_keys(
	array_filter(
		array(
			'the label stands above the row'     => false === $above || $above > strpos( $shared, '"className":"row ' ),
			'the field keeps its name unseen'    => 1 !== preg_match( $hidden, $shared ),
			'the captured label stays above the shared row' => false === $caption || false === $captured_row || $caption >= $captured_row || 1 !== preg_match( $hidden, $captured ),
			'a field alone in its row is labelled by the provider' => str_contains( $alone, '<label for="place"' ) || 1 === preg_match( $hidden, $alone ),
		)
	)
);
foreach ( $failed as $name ) {
	fwrite( STDERR, "FAIL: $name\n" );
}
echo $failed ? '' : "smoke-form-label-above-shared-row: passed\n";
exit( $failed ? 1 : 0 );
