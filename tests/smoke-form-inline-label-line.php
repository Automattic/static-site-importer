<?php
/**
 * A small inline label keeps the height of its field's text line.
 *
 * Jetpack makes every label a block, as tall as the label's own text. In the
 * source, an inline label above a full-width input sits in the field's line.
 *
 * Run: php tests/smoke-form-inline-label-line.php
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( $wp_root );
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';

// Field class => [ its CSS, whether the label is an inline line of its own ].
$fields = array(
	'plain'    => array( '', true ),
	'block'    => array( '.block label{display:block}', false ),
	'column'   => array( '.column{display:flex;flex-direction:column}', false ),
	'spaced'   => array( '.spaced label{margin-bottom:6px}', false ),
	'beside'   => array( '.beside input{width:200px}', false ),
	'wide'     => array( '@media (min-width:700px){.wide label{display:block}}', false ),
	'wide-row' => array( '@media (min-width:700px){.wide-row{display:flex}}', false ),
);
$html   = '<!doctype html><title>Contact</title><style>input{width:100%}label{font-size:12px}' . implode( '', array_column( $fields, 0 ) ) . '</style><main><form action="/send" method="post">';
foreach ( array_keys( $fields ) as $name ) {
	$html .= '<div class="' . $name . '"><label for="' . $name . '">Name</label><input id="' . $name . '" name="' . $name . '"></div>';
}
$plan        = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'index.html',
		'files'      => array( 'index.html' => $html . '<button>Send</button></form></main>' ),
	)
)->toArray()['source_reports']['wordpress_site_plan'];
$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
$entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
$form        = Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) ) )['forms'][0];
$css         = $form['provider_layout_overlay_css']['css'];
$expected    = array_keys( array_filter( array_values( array_column( $fields, 1 ) ) ) );
$inline      = array();
foreach ( explode( "\n", $css ) as $rule ) {
	if ( str_ends_with( $rule, '{display:inline}' ) && preg_match_all( '/label-(\d+)/', $rule, $matches ) ) {
		$inline = array_merge( $inline, array_map( 'intval', $matches[1] ) );
	}
}
if ( 'mapped' !== $form['status'] || $expected !== $inline ) {
	fwrite( STDERR, 'FAIL inline labels: ' . json_encode( $inline ) . ' expected ' . json_encode( $expected ) . "\n" . $css . "\n" );
	exit( 1 );
}
echo "PASS form inline label line\n";
