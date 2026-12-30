<?php
/** A generic radio field consumes its legend without inheriting any option label wrapper. */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( $wp_root );
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$html = '<main><form action="/contact" method="post"><fieldset class="choice-fieldset"><legend class="interest-caption" style="font-weight:700">I am interested in</legend><div class="choice-options">'
	. '<label class="selected"><input type="radio" name="topic" value="alpha" checked><svg width="18" height="18" viewBox="0 0 24 24" aria-hidden="true"><rect width="20" height="14" x="2" y="3"></rect></svg><span>Option alpha</span></label>'
	. '<label><input type="radio" name="topic" value="beta"><svg width="18" height="18" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle></svg><span>Option beta</span></label>'
	. '</div></fieldset><label>Your name <span>*</span><input type="text" name="name" required></label><button type="submit">Send</button></form></main>';
$plan = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray()['source_reports']['wordpress_site_plan'];
$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
$entities = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
$validated = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) );
$row = Static_Site_Importer_Form_Seeder::seed( $validated )['forms'][0];
$markup = $row['block_markup'] ?? '';

$checks = array(
	'form maps' => 'mapped' === $row['status'],
	'exactly one radio field' => 1 === substr_count( $markup, '<!-- wp:jetpack/field-radio ' ),
	'legend appears once' => 1 === substr_count( $markup, 'I am interested in' ),
	'legend captions the radio field with its presentation' => 1 === preg_match( '~<!-- wp:jetpack/field-radio [^\n]+-->\s*<div>\s*<!-- wp:jetpack/label \{[^\n]*"label":"I am interested in"[^\n]*"className":"interest-caption[ "][^\n]*"fontWeight":"700"~', $markup ),
	'option label class does not wrap the field' => ! preg_match( '/class="wp-block-group\b[^"]*\bselected\b/', $markup ) && ! str_contains( $markup, '"className":"selected' ),
	'both options are present' => str_contains( $markup, '"label":"Option alpha"' ) && str_contains( $markup, '"label":"Option beta"' ),
);
$failed = array_keys( array_filter( $checks, static fn( bool $passed ): bool => ! $passed ) );
foreach ( $failed as $name ) {
	fwrite( STDERR, "FAIL: {$name}\n" );
}
if ( $failed ) {
	fwrite( STDERR, substr( $markup, 0, 2000 ) . "\n" );
	exit( 1 );
}
echo "fieldset radio legend wrapper: ok\n";
