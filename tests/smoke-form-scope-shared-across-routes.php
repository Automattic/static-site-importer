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
// The scope is repeated in every overlay selector, so the length of the source
// form's id must not decide whether the form fits the overlay's CSS budget.
$long_form = static function ( string $id, int $size = 14 ): string {
	$html = '<main><form id="' . $id . '">';
	for ( $i = 0; $i < 10; ++$i ) {
		$html .= '<div><label for="f' . $i . '">Field ' . $i . '</label><input id="f' . $i . '" name="f' . $i . '" type="text" style="font-size:' . ( $size + $i ) . 'px;padding:' . ( 1 + $i ) . 'px 8px;border:1px solid #333;color:#123456;background-color:#fafafa"></div>';
	}
	// A plain button needs several rules of its own, each repeating the scope.
	for ( $i = 0; $i < 12; ++$i ) {
		$html .= '<button type="button" style="font-size:' . ( $size + $i ) . 'px;padding:' . ( 1 + $i ) . 'px 8px;border:1px solid #333;color:#123456">Choice ' . $i . '</button>';
	}
	return $html . '<button type="submit">Send</button></form></main>';
};
$seed = static function ( string ...$pages ): array {
	$forms = array();
	foreach ( $pages as $html ) {
		$fallback = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray()['fallbacks'][0];
		$forms[]  = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => array( $fallback ) ) )['forms'][0];
	}
	return Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $forms ) )['forms'];
};
$scope_of = static fn( array $row ): string => preg_match( '/\bssi-form-[a-z0-9-]+--[0-9]+\b/', $row['block_markup'] ?? '', $match ) ? $match[0] : '';
$generated = 'form-0a1b2c3d-4e5f-6071-8293-a4b5c6d7e8f9';
$rows      = array_merge(
	$seed( $long_form( 'quote' ) ),
	$seed( $long_form( $generated ), $long_form( $generated . '-copy', 15 ) ),
	$seed( $long_form( 'request-a-quote-for-the-north-office' ) ),
	$seed( $long_form( 'requestaquoteforthenorthoffice' ) )
);
$bytes     = array_map( static fn( array $row ): int => strlen( $row['provider_layout_overlay_css']['editor_css'] ?? '' ), $rows );
$checks    = array(
	'a long form with a short id maps'                       => 'mapped' === $rows[0]['status'] && $bytes[0] > 0,
	'the same form with a long generated id maps too'        => 'mapped' === $rows[1]['status'] && $bytes[1] > 0,
	'different forms whose ids start alike keep own classes' => '' !== $scope_of( $rows[1] ) && $scope_of( $rows[1] ) !== $scope_of( $rows[2] ),
	'a long readable id is cut between words'                => 'ssi-form-request-a-quote-for--1' === $scope_of( $rows[3] ),
	'a long single word is cut to the same length'           => 'ssi-form-requestaquoteforthen--1' === $scope_of( $rows[4] ),
);
foreach ( $checks as $label => $ok ) {
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: {$label} (editor CSS bytes: " . implode( ', ', $bytes ) . ")\n" );
		exit( 1 );
	}
}
// One form repeated on a page (a header dialog and content dialogs, say) is
// styled once. Under a sibling rule the engine marks each copy's button by
// its place, and a copy may differ in wording; neither changes the form's CSS.
$quote_form = static fn( string $title, string $padding = '11px' ): string => '<dialog><form class="quote"><h2>' . $title . '</h2><label>Name <input name="name" style="padding:' . $padding . '"></label><button class="send" type="submit">Send</button></form></dialog>';
$repeated   = '<!doctype html><html><head><style>.quote input{border:1px solid #bbc2c7;border-radius:10px;width:100%}.send{background:#142e43;border:1px solid #142e43}button{border:0}section~dialog{margin:0}</style></head><body><header>'
	. $quote_form( 'Ask us' ) . '</header><main><h1>Services</h1><section><p>What we do.</p></section>' . $quote_form( 'Ask us' ) . $quote_form( 'Ask us' ) . $quote_form( 'Request a visit' ) . $quote_form( 'Ask us', '23px' ) . '</main></body></html>';
$plan        = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $repeated ) ) )->toArray()['source_reports']['wordpress_site_plan'];
$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
$entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
$rows        = Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) ) )['forms'];
$markers = array_map( static fn( array $row ): string => preg_match( '/\bblocks-engine-control-[a-f0-9]{12}-[0-9]+\b/', $row['block_markup'] ?? '', $match ) ? $match[0] : '', $rows );
$scopes  = array_map( $scope_of, $rows );
$own     = array_filter( $rows, static fn( array $row ): bool => str_contains( $row['provider_layout_overlay_css']['css'] ?? '', 'padding:23px' ) );
$writes  = Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes( '/theme', 'Theme', '', array(), array(), array_column( $rows, 'provider_layout_overlay_css' ) );
$sheets  = array_filter( $writes, static fn( string $path ): bool => str_contains( $path, '/form-overlays-' ), ARRAY_FILTER_USE_KEY );
$checks  = array(
	'five forms map with styles'                            => 5 === count( array_filter( $rows, static fn( array $row ): bool => 'mapped' === $row['status'] && '' !== ( $row['provider_layout_overlay_css']['css'] ?? '' ) ) ),
	'the engine marks each repeated button by its place'    => ! in_array( '', $markers, true ) && 5 === count( array_unique( $markers ) ),
	'one form has its own styles'                           => 1 === count( $own ),
	'forms with the same styles share one class'            => 1 === count( array_unique( array_diff_key( $scopes, $own ) ) ),
	'a form with other styles keeps its own class'          => 1 === count( array_keys( $scopes, current( array_intersect_key( $scopes, $own ) ), true ) ),
	'each distinct style is delivered in one stylesheet'    => 2 === count( $sheets ),
);
foreach ( $checks as $label => $ok ) {
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: {$label} (classes: " . implode( ', ', $scopes ) . '; markers: ' . implode( ', ', $markers ) . '; stylesheets: ' . count( $sheets ) . ")\n" );
		exit( 1 );
	}
}
echo "OK\n";
