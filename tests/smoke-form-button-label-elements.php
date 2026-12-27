<?php
/**
 * A form button whose label is built from sibling inline text elements
 * (`<strong>Title</strong><span>Note</span>`) keeps each element, so author
 * rules that address one by tag name (`.pick strong`) still reach it. The
 * compiler reports the elements as `label_parts`; a part without `tag` is a
 * span, and a tag outside the text formatting list is rendered as one.
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI regression, using filesystem and output without WordPress.
require_once __DIR__ . '/fixtures/core-html-api.php';
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once dirname( __DIR__ ) . '/includes/integrations/jetpack/class-static-site-importer-provider-form-runtime.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/** Seed one form whose buttons carry the given label parts, by button name. */
$seed = static function ( array $parts ): string {
	$form        = '<form method="post" action="/ask"><button type="button" name="pick" class="pick"><strong>Garden Visit</strong><span class="pick__note">Walk the beds</span></button>'
		. '<label for="e">Email</label><input id="e" name="email" type="email"><button type="submit" name="send"><strong>Send</strong><small>We reply today</small></button></form>';
	$html        = '<!doctype html><html><head></head><body><main>' . $form . '</main></body></html>';
	$plan        = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray()['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
	// State the producer contract here, so the check does not depend on which
	// engine release is installed.
	foreach ( $entities[0]['controls'] as $index => $control ) {
		if ( isset( $parts[ $control['name'] ?? '' ] ) ) {
			$entities[0]['controls'][ $index ]['label_parts'] = $parts[ $control['name'] ];
		}
	}
	$validated = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) );
	return Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $validated['forms'] ) )['forms'][0]['block_markup'];
};

$markup = $seed(
	array(
		'pick' => array( array( 'classes' => '', 'text' => 'Garden Visit', 'tag' => 'strong' ), array( 'classes' => 'pick__note', 'text' => 'Walk the beds' ) ),
		'send' => array( array( 'classes' => '', 'text' => 'Send', 'tag' => 'strong' ), array( 'classes' => '', 'text' => 'We reply today', 'tag' => 'small' ) ),
	)
);
if ( in_array( '--emit-markup', $argv ?? array(), true ) ) {
	echo $markup;
	exit( 0 );
}
$unsafe = $seed(
	array(
		'pick' => array( array( 'classes' => '', 'text' => 'Garden <b>Visit</b>', 'tag' => 'script' ), array( 'classes' => '', 'text' => 'Walk the beds', 'tag' => 'span onclick=x' ) ),
	)
);

$checks = array(
	'a plain button keeps its label elements'  => str_contains( $markup, '<button type="button" class="wp-block-button__link wp-element-button"><strong>Garden Visit</strong><span class="pick__note">Walk the beds</span></button>' ),
	'a submit keeps its label elements'        => (bool) preg_match( '#<button type="submit"[^>]*><strong>Send</strong><small>We reply today</small></button>#', $markup ),
	'an unknown tag is rendered as a span'     => str_contains( $unsafe, '><span>Garden &lt;b&gt;Visit&lt;/b&gt;</span><span>Walk the beds</span></button>' ),
);
foreach ( $checks as $name => $ok ) {
	if ( ! $ok ) {
		fwrite( STDERR, 'FAIL: ' . $name . "\n" );
	}
}
echo in_array( false, $checks, true ) ? '' : "smoke-form-button-label-elements: passed\n";
exit( in_array( false, $checks, true ) ? 1 : 0 );
