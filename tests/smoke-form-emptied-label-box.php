<?php
/**
 * A grid cell that held only a label keeps its box once the provider field
 * renders the label. Empty, the editor would show it as a layout picker 120px
 * tall, so it carries the class the editor stylesheet hides that picker by.
 */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( $wp_root );
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$row    = static fn( string $name, string $type, string $label ): string => '<div style="display:grid;grid-template-columns:repeat(12,1fr);row-gap:8px"><div style="grid-row:1;grid-column:1 / span 12;display:flex"><label for="' . $name . '">' . $label . '</label></div><div style="grid-row:2;grid-column:1 / span 12"><input id="' . $name . '" name="' . $name . '" type="' . $type . '"></div></div>';
$result = ( new ArtifactCompiler() )->compile( array(
	'entrypoint' => 'index.html',
	'files'      => array( 'index.html' => '<!doctype html><title>Visit</title><main><form action="/send" method="post">' . $row( 'visitor', 'text', 'Visitor' ) . $row( 'email', 'email', 'Email' ) . '<button type="submit">Send</button></form></main>' ),
) )->toArray();
$plan        = $result['source_reports']['wordpress_site_plan'];
$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $item ): bool => 'forms' === ( $item['type'] ?? null ) ) );
$validated   = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan ) ) );
$markup      = Static_Site_Importer_Form_Seeder::seed( $validated )['forms'][0]['block_markup'];

$empty = array();
$walk  = static function ( array $blocks ) use ( &$walk, &$empty ): void {
	foreach ( $blocks as $block ) {
		if ( 'core/group' === $block['blockName'] && array() === $block['innerBlocks'] ) {
			$empty[] = $block;
		}
		$walk( $block['innerBlocks'] );
	}
};
$walk( parse_blocks( $markup ) );

$class    = 'static-site-importer-empty-visual-group';
$failures = array();
if ( 2 !== count( $empty ) ) {
	$failures[] = 'both label cells keep their box, got ' . count( $empty );
}
foreach ( $empty as $block ) {
	if ( ! str_contains( $block['attrs']['className'] ?? '', $class ) || ! str_contains( $block['innerHTML'], $class ) ) {
		$failures[] = 'an emptied box lacks the class: ' . trim( $block['innerHTML'] );
	}
}
if ( substr_count( $markup, '"' . $class ) + substr_count( $markup, ' ' . $class . '"' ) !== 2 * count( $empty ) ) {
	$failures[] = 'only emptied boxes carry the class';
}
if ( $failures ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" . $markup . "\n" );
	exit( 1 );
}
echo "Form emptied label box: ok\n";
