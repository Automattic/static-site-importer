<?php
/**
 * A form group that states only the form's id gives way to its one inner group.
 * The copy among the fields makes the provider form replace the whole form; the
 * page keeps the box of a form without it (smoke-form-kept-page-box.php).
 */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( $wp_root );
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$seed = static function ( string $css, string $form_attributes = ' id="inquiry"' ): array {
	$html = '<!doctype html><html lang="en"><head><title>Contact</title><style>*{box-sizing:border-box}.stack{display:grid;row-gap:16px}' . $css . '</style></head><body><main><h1>Contact</h1>'
		. '<form action="/contact" method="post"' . $form_attributes . '><div class="stack"><div class="field"><label for="name">Name</label><input id="name" name="name" type="text"></div>'
		. '<div class="field"><label for="email">Email</label><input id="email" name="email" type="email"></div><button type="submit">Send</button><p>We never share your name.</p></div></form></main></body></html>';
	$plan        = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray()['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
	$row         = Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) ) )['forms'][0];
	return array( 'status' => $row['status'], 'markup' => (string) $row['block_markup'], 'root' => parse_blocks( $row['block_markup'] )[0]['innerBlocks'][0] );
};
$is_stack = static fn( array $row ): bool => in_array( 'stack', explode( ' ', (string) ( $row['root']['attrs']['className'] ?? '' ) ), true );

$folded = $seed( '' );
$checks = array(
	'form maps'                             => 'mapped' === $folded['status'],
	'inner group replaces the form group'   => $is_stack( $folded ),
	'inner group takes the form id'         => 'inquiry' === ( $folded['root']['attrs']['anchor'] ?? '' ) && 1 === preg_match( '/^\s*<div(?=[^>]* id="inquiry")(?=[^>]* class="wp-block-group [^"]*\bstack\b)[^>]*>/', $folded['root']['innerHTML'] ),
	'the id is saved once'                  => 1 === substr_count( $folded['markup'], ' id="inquiry"' ),
	'fields stay in the inner group'        => 4 === count( $folded['root']['innerBlocks'] ),
	'a form without an id folds too'        => $is_stack( $seed( '', '' ) ),
	'a painted form keeps its group'        => ! $is_stack( $seed( 'form{background:#eee}' ) ),
	'a padded form keeps its group'         => ! $is_stack( $seed( '#inquiry{padding:20px}' ) ),
	'a rule through the id keeps the group' => ! $is_stack( $seed( '#inquiry .stack{column-gap:4px}' ) ),
	'a capped inner group keeps the form'   => ! $is_stack( $seed( '.stack{max-width:400px}' ) ),
	'a cap at one width keeps the form'     => ! $is_stack( $seed( '@media(max-width:600px){.stack{max-width:300px}}' ) ),
	'an inner margin keeps the form'        => ! $is_stack( $seed( '.stack{margin:10px 20px}' ) ),
	'a form class keeps the form group'     => ! $is_stack( $seed( '.shell{color:red}', ' id="inquiry" class="shell"' ) ),
);
$failures = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
foreach ( $failures as $failure ) {
	fwrite( STDERR, "FAIL: {$failure}\n" );
}
echo count( $checks ) . ' checks, ' . count( $failures ) . " failures\n";
exit( array() === $failures ? 0 : 1 );
