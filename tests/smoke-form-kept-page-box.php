<?php
/**
 * The page keeps the box of a form that holds copy beside its fields. The
 * provider form replaces only the group in that box, so the stored page holds
 * the box, with its id, once.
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

$seed = static function ( string $css, string $before = '', string $inside = '' ): array {
	$html        = '<!doctype html><html lang="en"><head><title>Contact</title><style>.panel{width:600px;margin:0 0 20px;padding:12px;background:#eee}.fields{display:grid;row-gap:16px}' . $css . '</style></head><body><main><h1>Contact</h1>'
		. '<form action="/contact" method="post" id="inquiry" class="panel">' . $before . '<div class="fields"><div class="field"><label for="name">Name</label><input id="name" name="name" type="text"></div>'
		. '<div class="field"><label for="email">Email</label><input id="email" name="email" type="email"></div><button type="submit">Send</button>' . $inside . '</div></form></main></body></html>';
	$plan        = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray()['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
	$row         = Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) ) )['forms'][0];
	$search      = (string) $entities[0]['bindings'][0]['search_block_markup'];
	$page        = implode( '', array_column( array_merge( $plan['pages'], $plan['template_parts'] ?? array() ), 'canonical_block_markup' ) );
	return array(
		'status'  => $row['status'],
		'stored'  => str_replace( $search, (string) $row['block_markup'], $page ),
		'placed'  => str_contains( $page, $search ),
		'overlay' => $row['provider_layout_overlay_css'],
		'root'    => parse_blocks( $row['block_markup'] )[0]['innerBlocks'][0] ?? array(),
	);
};
$has_class = static fn( array $row, string $name ): bool => in_array( $name, explode( ' ', (string) ( $row['root']['attrs']['className'] ?? '' ) ), true );
$container = static fn( array $row, string $surface ): string => preg_match( '/^\.(ssi-form-[a-z0-9-]+)(?:\.\1)?\.jetpack-contact-form-container\{([^}]*)\}/m', (string) ( $row['overlay'][ $surface ] ?? '' ), $found ) ? $found[2] : '';

$plain = $seed( '' );
// Copy beside the group stays on the page, in the form's box.
$copy  = $seed( '', '<p>Write to us.</p>' );
// The form is the page's row, and its group is an item that fills it.
$row   = $seed( '.panel{display:flex}.fields{flex-grow:1;width:100%}', '<div class="paint" style="position:absolute;inset:0;background:#ccc"></div>' );
$child = $seed( '#inquiry > .fields{column-gap:4px}' );
// Copy inside the group leaves no group of fields alone, so the provider replaces the whole form.
$whole  = $seed( '', '', '<p>We never share your name.</p>' );
$checks = array(
	'the forms map in place'                         => array() === array_filter( array( $plain, $copy, $row, $child, $whole ), static fn( array $form ): bool => 'mapped' !== $form['status'] || ! $form['placed'] ),
	'the stored page holds the id once'              => 1 === substr_count( $plain['stored'], ' id="inquiry"' ),
	'the stored page holds the box once'             => 1 === substr_count( $plain['stored'], '"className":"panel' ),
	'the provider form holds the group of fields'    => $has_class( $plain, 'fields' ) && 3 === count( $plain['root']['innerBlocks'] ),
	'copy beside the fields stays in the one box'    => 1 === substr_count( $copy['stored'], ' id="inquiry"' ) && 1 === substr_count( $copy['stored'], 'Write to us.' ),
	'a row holds its box once'                       => 1 === substr_count( $row['stored'], ' id="inquiry"' ) && $has_class( $row, 'fields' ),
	'the container fills the row'                    => str_contains( $container( $row, 'css' ), 'flex-grow:1' ),
	'a rule for a child of the form keeps its box'   => $has_class( $child, 'panel' ),
	'the whole form keeps its box'                   => 1 === substr_count( $whole['stored'], ' id="inquiry"' ) && 1 === substr_count( $whole['stored'], '"className":"panel' ),
);
// The provider's editor stylesheet sets its list 16px below the form's place.
$checks['the editor sets the group where the page does'] = 1 === preg_match( '/> div\.jetpack-contact-form\{margin-top:0!important\}/', (string) $plain['overlay']['editor_css'] );
foreach ( array( 'css', 'editor_css' ) as $surface ) {
	$checks[ "$surface: the container states no size of the box" ] = ! str_contains( (string) $plain['overlay'][ $surface ], '600px' );
	$checks[ "$surface: the overlay keeps the group's margins" ]   = ! str_contains( (string) $plain['overlay'][ $surface ], '> div.wp-block-group{margin' );
}
$failures = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
foreach ( $failures as $failure ) {
	fwrite( STDERR, "FAIL: {$failure}\n" );
}
echo count( $checks ) . ' checks, ' . count( $failures ) . " failures\n";
exit( array() === $failures ? 0 : 1 );
