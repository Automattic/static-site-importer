<?php
/**
 * A choice the source highlights with `label:has(:checked)` looks chosen on the
 * provider's option, and only there. The editor paints the option the source
 * shows chosen.
 *
 * The producer reports that look as a checked variant of the label. An engine
 * that predates it gets the variant stated here, as the producer reports it.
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

$html        = '<!doctype html><html><head><title>Quote</title><style>.choices{display:grid;grid-template-columns:1fr 1fr}.choices label{display:flex;padding:12px;border:1px solid #123;background:#fff}'
	. '.choices label:has(:checked){background:#fc0;box-shadow:1px 2px}</style></head><body><main><form method="post"><fieldset><legend>What needs cleaning?</legend><div class="choices">'
	. '<label><input type="radio" name="space" value="House" checked> House</label><label><input type="radio" name="space" value="Office"> Office</label></div></fieldset>'
	. '<label>Name<input name="customer"></label><button type="submit">Send</button></form></main></body></html>';
$plan        = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray()['source_reports']['wordpress_site_plan'];
$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
$validated   = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan ) ) );
$graph       = &$validated['forms'][0]['presentation_graph'];
if ( ! array_filter( $graph['variants'], static fn( array $variant ): bool => 'checked' === ( $variant['condition']['state'] ?? null ) ) ) {
	foreach ( array( 0, 1 ) as $index ) {
		$graph['variants'][] = array(
			'index'       => $index,
			'role'        => 'label',
			'condition'   => array( 'kind' => 'state', 'state' => 'checked' ),
			'style_patch' => array( 'background' => '#fc0', 'box_shadow' => '1px 2px' ),
			'precedence'  => array(),
			'provenance'  => array(),
		);
	}
}
unset( $graph );
$row    = Static_Site_Importer_Form_Seeder::seed( $validated )['forms'][0];
$look   = '\{background:#fc0!important;box-shadow:1px 2px!important\}';
$front  = (string) ( $row['provider_layout_overlay_css']['css'] ?? '' );
$editor = (string) ( $row['provider_layout_overlay_css']['editor_css'] ?? '' );
$failed = array_keys(
	array_filter(
		array(
			'the form maps'                            => 'mapped' !== $row['status'],
			'a chosen option takes the source look'    => 1 !== preg_match( '/__option-0:has\(> input:checked\),[^{}]*__option-1:has\(> input:checked\)' . $look . '/', $front ),
			'the editor paints the source-chosen one'  => 1 !== preg_match( '/__option-0' . $look . '/', $editor ) || 1 === preg_match( '/__option-1' . $look . '/', $editor ),
			'an option at rest does not'               => 1 === preg_match( '/__option-[01]' . $look . '/', $front ),
		)
	)
);
foreach ( $failed as $name ) {
	fwrite( STDERR, "FAIL: $name\n" );
}
echo $failed ? '' : "smoke-form-chosen-option-look: passed\n";
exit( $failed ? 1 : 0 );
