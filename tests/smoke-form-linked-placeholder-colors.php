<?php
/** Regression for #2306: linked source CSS preserves placeholders in the frontend and the editor. */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-site-plan-persistence.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$result      = ( new ArtifactCompiler() )->compile( array(
	'entrypoint' => 'index.html',
	'files'      => array(
		'index.html'      => file_get_contents( __DIR__ . '/fixtures/linked-placeholder-form.html' ),
		'assets/form.css' => file_get_contents( __DIR__ . '/fixtures/assets/form.css' ),
	),
) )->toArray();
$plan        = $result['source_reports']['wordpress_site_plan'];
$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
$validated   = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan ) ) );
$row         = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $validated['forms'] ) )['forms'][0];
$overlay     = $row['provider_layout_overlay_css'];
$state       = array( 'theme_dir' => '/tmp/linked-placeholder-theme', 'theme' => array( 'slug' => 'linked-placeholder' ), 'resolved' => array( 'writes' => $plan['writes'] ) );
$writes      = Static_Site_Importer_Site_Plan_Persistence::provider_layout_stylesheet_writes( $state, array( $overlay ) );
$scope       = Static_Site_Importer_Stylesheet_Materializer::FORM_PLACEHOLDER_SCOPE;
$form_scope  = array_key_first( Static_Site_Importer_Stylesheet_Materializer::partition_overlays( array( $overlay ) )['forms'] );
$form_target = 'assets/css/form-overlays-' . $form_scope . '.css';
$form_path   = $state['theme_dir'] . '/' . $form_target;
$assets      = array();
$checks      = array( 'fixture maps' => 'mapped' === $row['status'] && empty( $validated['errors'] ) );
foreach ( $plan['writes'] as $write ) {
	$target = $write['target_path'];
	if ( ! str_starts_with( $target, 'assets/assets/' ) || ! str_ends_with( $target, '.css' ) ) {
		continue;
	}
	$path = $state['theme_dir'] . '/' . $target;
	$assets[ $target ] = $writes[ $path ] ?? $write['payload']['data'];
	// Engine support sheets (for example the source's default body margin) carry no form CSS.
	if ( 'assets/assets/form.css' !== $target ) {
		continue;
	}
	$checks[ $target . ' preserves authored placeholders' ] = str_contains( $assets[ $target ], 'input' . $scope . '::placeholder' );
	$checks[ $target . ' does not duplicate provider overlay' ] = ! str_contains( $assets[ $target ], '::placeholder{color:revert-layer}' );
}
$checks['one linked stylesheet serves the frontend and the editor'] = isset( $assets['assets/assets/form.css'] ) && array() === array_filter( array_keys( $assets ), static fn( string $path ): bool => str_ends_with( $path, '.editor.css' ) );
$repeat_state = $state;
foreach ( $repeat_state['resolved']['writes'] as &$write ) {
	$path = $state['theme_dir'] . '/' . $write['target_path'];
	$write['payload']['data'] = $writes[ $path ] ?? $write['payload']['data'];
}
unset( $write );
$repeat = Static_Site_Importer_Site_Plan_Persistence::provider_layout_stylesheet_writes( $repeat_state, array( $overlay ) );
foreach ( $assets as $target => $css ) {
	$checks[ $target . ' is idempotent' ] = ( $repeat[ $state['theme_dir'] . '/' . $target ] ?? $css ) === $css;
}
$style  = $writes[ $state['theme_dir'] . '/style.css' ] ?? '';
$editor = $writes[ $state['theme_dir'] . '/assets/css/editor-style.css' ] ?? '';
$checks['style.css carries one theme header'] = 1 === substr_count( $style, 'Theme Name:' ) && str_contains( $style, 'Theme Name: linked-placeholder' );
$checks['editor-style.css carries no theme header'] = ! str_contains( $editor, 'Theme Name:' );
$checks['style.css carries no form overlay selector'] = 0 === preg_match( '/\.ssi-(?:form|node)-[a-f0-9]{12}/', $style );
$checks['the form stylesheet carries the frontend overlay'] = str_contains( $writes[ $form_path ] ?? '', '::placeholder{color:revert-layer}' );
$functions = $writes[ $state['theme_dir'] . '/functions.php' ] ?? '';
$checks['the plan references the external overlay without injecting it during render'] = str_contains( $functions, $form_target ) && ! str_contains( $functions, 'render_block_jetpack/contact-form' ) && ! str_contains( $functions, "wp_add_inline_style( 'static-site-importer-form-overlays" );
$resolved_state = $state;
foreach ( $resolved_state['resolved']['writes'] as &$write ) {
	if ( 'style.css' === $write['target_path'] ) {
		$write['payload']['data'] = Static_Site_Importer_Stylesheet_Materializer::scaffold_style_css( 'linked-placeholder', 'linked-placeholder' );
	}
}
unset( $write );
$resolved_style = Static_Site_Importer_Site_Plan_Persistence::provider_layout_stylesheet_writes( $resolved_state, array( $overlay ) )[ $state['theme_dir'] . '/style.css' ] ?? '';
$checks['a resolved scaffold header is kept once with its text domain'] = 1 === substr_count( $resolved_style, 'Theme Name:' ) && str_contains( $resolved_style, 'Text Domain: linked-placeholder' );
$checks['no forms leave assets alone'] = array() === Static_Site_Importer_Site_Plan_Persistence::provider_layout_stylesheet_writes( $state, array() );
if ( in_array( '--json', $argv, true ) ) {
	echo json_encode( array( 'assets' => $assets, 'css' => $writes[ $state['theme_dir'] . '/style.css' ] . "\n" . ( $writes[ $form_path ] ?? '' ), 'editor' => $writes[ $state['theme_dir'] . '/assets/css/editor-style.css' ], 'overlay' => $overlay['css'], 'markup' => $row['block_markup'] ) );
	exit;
}
$failures = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
foreach ( $failures as $failure ) {
	fwrite( STDERR, 'FAIL: ' . $failure . "\n" );
}
echo count( $checks ) . ' checks, ' . count( $failures ) . " failures\n";
exit( empty( $failures ) ? 0 : 1 );
