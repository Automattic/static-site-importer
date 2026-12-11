<?php
/** The same form captured on several routes shares one generated class and rule set. */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once $wp_root . '/wp-includes/utf8.php';
require_once $wp_root . '/wp-includes/kses.php';
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';

$form = str_replace( '<form ', '<form id="Request-A-Quote" ', file_get_contents( __DIR__ . '/fixtures/form-readable-boxes.html' ) );
$other = str_replace( '<form ', '<form id="Request-A-Quote" ', file_get_contents( __DIR__ . '/fixtures/form-context-spacing.html' ) );
$plan = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile( array(
	'entrypoint' => 'index.html',
	'files'      => array( 'index.html' => $form, 'about.html' => $form, 'contact.html' => $other ),
) )->toArray()['source_reports']['wordpress_site_plan'];
$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
$entities = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
$declarations = array();
foreach ( $entities as $index => $entity ) {
	$declarations[ 'form-' . $index ] = array(
		'adapter'  => Static_Site_Importer_Form_Seeder::adapter(),
		'manifest' => Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => array( $entity ) ) ),
		'required' => true,
	);
}
$result = Static_Site_Importer_Entity_Materializer_Registry::materialize_lifecycle_entities( array( 'entities' => $declarations ), array() );
if ( null !== $result['error'] ) {
	fwrite( STDERR, "FAIL: form declarations must materialize\n" );
	exit( 1 );
}
$rows = array_merge( ...array_column( $result['reports'], 'forms' ) );

$by_page = array();
foreach ( $rows as $row ) {
	if ( empty( $row['runtime_mapped'] ) || ! preg_match( '/\bssi-form-request-a-quote--[1-9][0-9]*\b/', $row['block_markup'], $scope ) ) {
		fwrite( STDERR, 'FAIL: every form maps with a generated class (' . $row['source_path'] . ")\n" );
		exit( 1 );
	}
	if ( ! preg_match( '/\bssi-form__(?:[a-z][a-z0-9-]*_[0-9]+__)?field-[0-9]+\b/', $row['block_markup'] ) || ! preg_match( '/\bssi-form__(?:[a-z][a-z0-9-]*_[0-9]+__)?submit-[0-9]+\b/', $row['block_markup'] ) || str_contains( $row['block_markup'], 'ssi-node-' ) ) {
		fwrite( STDERR, "FAIL: mapped fields must carry readable role hooks\n" );
		exit( 1 );
	}
	$overlay = Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $row['provider_layout_overlay_css'] );
	if ( null === $overlay || ! str_contains( $overlay['css'], '.' . $scope[0] . ' ' ) || ! str_contains( $overlay['editor_css'], '.' . $scope[0] . ' ' ) ) {
		fwrite( STDERR, "FAIL: the readable scope must reach validated frontend and editor CSS\n" );
		exit( 1 );
	}
	$by_page[ basename( $row['source_path'] ) ][] = array( $scope[0], $row['block_markup'], $overlay );
}
ksort( $by_page );
$checks = array(
	'Every captured route has its form'                         => array( 'about.html', 'contact.html', 'index.html' ) === array_keys( $by_page ),
	'The same form on two routes has one class, markup and CSS' => $by_page['index.html'] === $by_page['about.html'],
	'A differently presented form keeps its own class'          => $by_page['index.html'][0][0] !== $by_page['contact.html'][0][0],
);
foreach ( $checks as $label => $ok ) {
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: {$label}\n" );
		exit( 1 );
	}
}
// Different forms may have the same control roles and indices. Their CSS hooks
// must still be distinct, including when both forms render in one document.
$field_hooks = static function ( string $markup ): array {
	preg_match_all( '/\bssi-form__(?:[a-z][a-z0-9-]*_[0-9]+__)?field-[0-9]+(?=["\s])/', $markup, $matches );
	return $matches[0];
};
if ( array_intersect( $field_hooks( $by_page['index.html'][0][1] ), $field_hooks( $by_page['contact.html'][0][1] ) ) ) {
	fwrite( STDERR, "FAIL: different forms must not reuse generated field hooks\n" );
	exit( 1 );
}

// The runtime must use the form block's class, not a readable name in an
// unrelated attribute, label, or child class that happens to look like one.
$scope = $by_page['index.html'][0][0];
$prefix = '<div class="jetpack-contact-form-container" title="ssi-form-contact--9"><form>';
$child = '<div class="wp-block-jetpack-contact-form ' . $scope . '"><p class="ssi-form-contact--8">ssi-form-contact--7</p></div>';
$rendered = $prefix . $child . '</form></div>';
$expected = str_replace( 'class="jetpack-contact-form-container"', 'class="jetpack-contact-form-container ' . $scope . '"', $rendered );
$unmapped = $prefix . str_replace( ' ' . $scope, '', $child ) . '</form></div>';
// A following form (for example, after a provider success notice) cannot
// lend its scope to an earlier container whose form body is absent.
$adjacent = '<div class="jetpack-contact-form-container"><div>Thanks!</div></div>' . $rendered;
$nested   = '<div class="jetpack-contact-form-container">' . $rendered . '</div>';
if ( $expected !== Static_Site_Importer_Provider_Form_Runtime_V1::project_form_container_scope( $rendered )
	|| $unmapped !== Static_Site_Importer_Provider_Form_Runtime_V1::project_form_container_scope( $unmapped )
	|| $adjacent !== Static_Site_Importer_Provider_Form_Runtime_V1::project_form_container_scope( $adjacent )
	|| $nested !== Static_Site_Importer_Provider_Form_Runtime_V1::project_form_container_scope( $nested ) ) {
	fwrite( STDERR, "FAIL: only the mapped form's class can select its container overlay\n" );
	exit( 1 );
}
echo "OK\n";
