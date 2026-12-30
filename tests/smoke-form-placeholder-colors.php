<?php
/** Regression for #2296: author placeholder colours survive provider resets. */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-stylesheet-materializer.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$result      = ( new ArtifactCompiler() )->compile( array(
	'entrypoint' => 'index.html',
	'files'     => array( 'index.html' => file_get_contents( __DIR__ . '/fixtures/placeholder-form.html' ) ),
) )->toArray();
$plan        = $result['source_reports']['wordpress_site_plan'];
$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
$validated   = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan ) ) );
$row         = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $validated['forms'] ) )['forms'][0];
$css         = implode( "\n", array_map( static fn( array $write ): string => str_ends_with( $write['target_path'], '.css' ) ? $write['payload']['data'] : '', $plan['writes'] ) );
$overlay     = $row['provider_layout_overlay_css'];
$writes      = Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes( '/tmp/placeholder-theme', 'Placeholder', $css, array(), array(), array( $overlay ) );
$stylesheet  = $writes['/tmp/placeholder-theme/style.css'];
preg_match( '/\.(ssi-form-[a-z][a-z0-9-]*--[0-9]+)/', $overlay['css'], $match );
$form_path   = '/tmp/placeholder-theme/assets/css/form-overlays-' . $match[1] . '.css';
$existing    = Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes( '/tmp/placeholder-theme', 'Placeholder', '', array(), array(), array( $overlay ), array( '/tmp/placeholder-theme/style.css' => $css ) );
$scope       = Static_Site_Importer_Stylesheet_Materializer::FORM_PLACEHOLDER_SCOPE;
$repeat      = Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes( '/tmp/placeholder-theme', 'Placeholder', '', array(), array(), array( $overlay ), array( '/tmp/placeholder-theme/style.css' => $stylesheet ) );
$plain       = Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes( '/tmp/placeholder-theme', 'Placeholder', '', array(), array(), array(), array( '/tmp/placeholder-theme/style.css' => $css ) );
$fallback    = Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes( '/tmp/placeholder-theme', 'Placeholder', 'input,textarea{color:#123456}', array(), array(), array( $overlay ) );
$layered     = Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes( '/tmp/placeholder-theme', 'Placeholder', '@layer base{::placeholder{color:#9ca3af;opacity:.8}}', array(), array(), array( $overlay ) );
// A second, differently scoped form must not grow any projected selector.
$second_css  = str_replace( $match[1], 'ssi-form-0123456789ab', $overlay['css'] );
$second      = array( 'schema' => $overlay['schema'], 'css' => $second_css, 'sha256' => hash( 'sha256', $second_css ), 'bytes' => strlen( $second_css ) );
$two_forms   = Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes( '/tmp/placeholder-theme', 'Placeholder', $css, array(), array(), array( $overlay, $second ) );
$second_path = '/tmp/placeholder-theme/assets/css/form-overlays-ssi-form-0123456789ab.css';
// The frontend loads style.css before the scoped form overlay stylesheet.
$frontend    = $stylesheet . "\n" . ( $writes[ $form_path ] ?? '' );
$checks      = array(
	'fixture maps' => 'mapped' === $row['status'] && empty( $validated['errors'] ),
	'frontend author placeholder replay' => str_contains( $stylesheet, 'input' . $scope . '::placeholder' ),
	'editor author placeholder replay' => str_contains( $writes['/tmp/placeholder-theme/assets/css/editor-style.css'], 'textarea' . $scope . '::placeholder' ),
	'existing stylesheet path replays too' => str_contains( $existing['/tmp/placeholder-theme/style.css'], 'input' . $scope . '::placeholder' ),
	'repeated materialization does not duplicate source selectors' => substr_count( $repeat['/tmp/placeholder-theme/style.css'], $scope ) === substr_count( $stylesheet, $scope ),
	'without forms source remains unchanged' => $plain['/tmp/placeholder-theme/style.css'] === $css,
	'no authored placeholder keeps fallback' => ! str_contains( $fallback['/tmp/placeholder-theme/style.css'], $scope ) && str_contains( $fallback[ $form_path ] ?? '', '::placeholder{color:revert-layer}' ),
	'style.css carries no form overlay selector' => 0 === preg_match( '/\.ssi-(?:form|node)-[a-f0-9]{12}/', $stylesheet . $existing['/tmp/placeholder-theme/style.css'] . $fallback['/tmp/placeholder-theme/style.css'] ),
	'form stylesheet carries the frontend overlay' => isset( $writes[ $form_path ] ) && str_contains( $writes[ $form_path ], trim( $overlay['css'] ) ) && $writes[ $form_path ] === $existing[ $form_path ],
	'editor stylesheet keeps the overlay' => str_contains( $writes['/tmp/placeholder-theme/assets/css/editor-style.css'], trim( $overlay['css'] ) ),
	'placeholder scope size does not grow with forms' => $two_forms['/tmp/placeholder-theme/style.css'] === $stylesheet,
	'each form scope has its own stylesheet' => $two_forms[ $form_path ] === $writes[ $form_path ] && trim( $two_forms[ $second_path ] ) === trim( $second_css ),
);
if ( in_array( '--json', $argv, true ) ) {
	echo json_encode( array( 'css' => $frontend, 'overlay' => $overlay['css'], 'editor' => $writes['/tmp/placeholder-theme/assets/css/editor-style.css'], 'markup' => $row['block_markup'], 'layered' => array( $layered['/tmp/placeholder-theme/style.css'] . "\n" . ( $layered[ $form_path ] ?? '' ), $layered['/tmp/placeholder-theme/assets/css/editor-style.css'] ), 'fallback' => $fallback['/tmp/placeholder-theme/style.css'] . "\n" . ( $fallback[ $form_path ] ?? '' ) ) );
	exit;
}
$failures = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
foreach ( $failures as $failure ) {
	fwrite( STDERR, 'FAIL: ' . $failure . "\n" );
}
echo count( $checks ) . ' checks, ' . count( $failures ) . " failures\n";
exit( $failures ? 1 : 0 );
