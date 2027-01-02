<?php
/**
 * The question above a row of choices keeps its look and place. The provider
 * puts its words into a span of its own, which a source `span` rule for notes
 * must not reach, and the space between question and choices stays between them.
 * A select takes the text size of its label, not the provider's.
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

$overlay = static function ( string $css ): string {
	$html        = '<!doctype html><html><head><title>Quote</title><style>form{font-weight:bold}form span{font-weight:400}.choices{display:grid;grid-template-columns:1fr 1fr;margin-top:8px}' . $css . '</style></head><body><main><form method="post">'
		. '<fieldset><legend>What needs cleaning?</legend><div class="choices"><label><input type="radio" name="space" value="House" checked> House</label><label><input type="radio" name="space" value="Office"> Office</label></div></fieldset>'
		. '<label>Name<input name="customer"></label><label>How often?<select name="often"><option>Once</option><option>Weekly</option></select></label><button type="submit">Send</button></form></main></body></html>';
	$plan        = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray()['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
	return (string) ( Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) ) )['forms'][0]['provider_layout_overlay_css']['css'] ?? '' );
};
$css     = $overlay( '' );
$list    = '/__wrapper-1\{[^}]*margin-top:8px!important/';
$wrapper = '/__wrapper-1-destination-row\{[^}]*margin-top:0!important/';
$varied  = $overlay( '@media(max-width:600px){.choices{margin-top:20px}}' );
$failed  = array_keys(
	array_filter(
		array(
			'the provider spans follow the text around them' => ! str_contains( $css, ' span:where(.grunion-label-text,.grunion-radio-label,.grunion-field-text){font:inherit;' ),
			'a select follows its label'                     => ! str_contains( $css, '.contact-form__select-wrapper{font-size:inherit}' ),
			'the space stands between question and choices'  => 1 !== preg_match( $list, $css ) || 1 !== preg_match( $wrapper, $css ),
			'a space that changes by width stays the source\'s' => 1 === preg_match( $list, $varied ) || 1 === preg_match( $wrapper, $varied ),
		)
	)
);
foreach ( $failed as $name ) {
	fwrite( STDERR, "FAIL: $name\n" );
}
echo $failed ? '' : "smoke-form-choice-caption-place: passed\n";
exit( $failed ? 1 : 0 );
