<?php
/**
 * A source can hold a choice's text in an element that cuts off what the text
 * draws beyond it. The provider prints the text in an element of its own: that
 * one cuts it off too, where the option lays it out as a box.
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

$seed = static function ( bool $clipped, string $display = 'flex' ): array {
	$choices = '';
	foreach ( array( 'Monday', 'Tuesday', 'Friday' ) as $day ) {
		$choices .= '<label class="pill"><input type="checkbox" name="' . $day . '"><span class="name">' . $day . '</span></label>';
	}
	$html        = '<!doctype html><html><head><title>Visit</title><style>.days{display:grid;grid-template-columns:1fr 1fr;gap:8px;border:0}.pill{display:' . $display . ';width:100%;padding:8px;border:1px solid #a63;border-radius:20px;background:#edc}.pill input{position:absolute;width:1px;height:1px;margin:-1px;opacity:0}.name{overflow:hidden}</style></head><body><main><form action="/send" method="post"><label for="name">Name</label><input id="name" name="name"><p id="days-caption">Days</p><fieldset aria-labelledby="days-caption"><div class="days">' . $choices . '</div></fieldset><button type="submit">Send</button></form></main></body></html>';
	$plan        = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray()['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
	// An engine that predates the fact gets it stated here, as the producer reports it.
	foreach ( $entities[0]['controls'] as &$control ) {
		unset( $control['choice_text_clipped'] );
		if ( $clipped && 'checkbox' === ( $control['type'] ?? '' ) ) {
			$control['choice_text_clipped'] = true;
		}
	}
	unset( $control );
	return Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) ) )['forms'][0];
};
$clips  = static fn( array $row, string $surface = 'css' ): int => preg_match( '/^([^{}]+)\{overflow:hidden!important\}$/m', (string) $row['provider_layout_overlay_css'][ $surface ], $rule ) ? preg_match_all( '/__option-\d+ > span(?=,|$)/', $rule[1] ) : 0;
$row    = $seed( true );
$checks = array(
	'the form maps to native choices'          => 'mapped' === $row['status'] && 3 === substr_count( (string) $row['block_markup'], '<!-- wp:jetpack/option ' ),
	'each choice cuts off its text'            => 3 === $clips( $row ),
	'the overlay is admitted'                  => null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $row['provider_layout_overlay_css'] ),
	'the editor shows the text it edits whole' => 0 === $clips( $row, 'editor_css' ),
	'text the source lets out stays whole'     => 0 === $clips( $seed( false ) ),
	'text on a line has no box to cut'         => 0 === $clips( $seed( true, 'block' ) ),
);
foreach ( $checks as $name => $ok ) {
	if ( ! $ok ) {
		fwrite( STDERR, 'FAIL: ' . $name . "\n" );
	}
}
echo in_array( false, $checks, true ) ? (string) $row['provider_layout_overlay_css']['css'] . "\n" : "smoke-form-option-text-clip: passed\n";
exit( in_array( false, $checks, true ) ? 1 : 0 );
