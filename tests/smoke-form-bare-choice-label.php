<?php
/**
 * A checkbox's wrapping `<label>` that states nothing but its line box (a plain
 * `label { display:inline-block; margin-bottom:.5rem }`) adds no group: the
 * checkbox field takes that box itself. A label the author classed or painted
 * stays a group the owner can select.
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

$seed = static function ( string $label_attrs, string $css ): array {
	$html        = '<!doctype html><html><head><title>Contact</title><style>label{display:inline-block;margin-bottom:.5rem}' . $css . '</style></head><body><main><form>'
		. '<div class="field"><input type="email" name="email" placeholder="Email"></div>'
		. '<div class="terms"><label' . $label_attrs . '><input type="checkbox" name="legal" value="1">I accept the <a href="/privacy/">privacy policy</a></label></div>'
		. '<button type="submit">Send</button></form></main></body></html>';
	$plan        = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray()['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
	return Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) ) )['forms'][0];
};

$parents = static function ( array $blocks, string $parent = '' ) use ( &$parents ): array {
	$found = array();
	foreach ( $blocks as $block ) {
		if ( 'jetpack/field-checkbox' === $block['blockName'] ) {
			$found[] = $parent;
		}
		array_push( $found, ...$parents( $block['innerBlocks'], $block['blockName'] . ' ' . ( $block['attrs']['className'] ?? '' ) ) );
	}
	return $found;
};
$failures = 0;
$check    = static function ( string $name, bool $ok ) use ( &$failures ): void {
	if ( ! $ok ) {
		++$failures;
		fwrite( STDERR, "FAIL: $name\n" );
	}
};

$cases = array(
	'plain label'                  => array( '', '', false ),
	'compiled selector class only' => array( ' class="be-m-1aca80e8b5"', '', false ),
	'author class'                 => array( ' class="consent"', '', true ),
	'painted label'                => array( '', 'label{background:#eee;padding:8px}', true ),
	'label that changes by width'  => array( '', '@media (max-width:600px){label{display:block}}', true ),
);
foreach ( $cases as $name => list( $attrs, $css, $keeps_group ) ) {
	$row   = $seed( $attrs, $css );
	$found = $parents( parse_blocks( $row['block_markup'] ) );
	$check( "$name: form maps", 'mapped' === $row['status'] );
	$check( "$name: checkbox parent", 1 === count( $found ) && $keeps_group !== str_contains( $found[0], 'terms' ) );
	$sheet = (string) ( $row['provider_layout_overlay_css']['css'] ?? '' );
	$box   = 1 === preg_match( '/__label-1\{[^}]*display:inline-block;margin-bottom:\.5rem\}/', $sheet );
	$bare  = 1 === preg_match( '/__field-1-wrap\{display:contents\}/', $sheet );
	$check( "$name: label box", $keeps_group ? ! $box && ! $bare : $box && $bare );
}
echo $failures ? '' : "smoke-form-bare-choice-label: passed\n";
exit( $failures ? 1 : 0 );
