<?php
/**
 * A field label the source keeps in the layout but hides with
 * `height:0;visibility:hidden` stays unpainted on the front end, with the
 * required marker inside it, while the editor keeps it visible for editing.
 * A label the source mutes with `opacity` stays muted there the same way.
 *
 * The producer reports the label's and marker's resolved paint in the
 * presentation graph (Blocks Engine FormPresentationGraphBuilder). An engine
 * that predates that fact gets it stated here, as the producer reports it.
 *
 * @package StaticSiteImporter
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- Standalone CLI fixture I/O.
require_once __DIR__ . '/fixtures/core-html-api.php';
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$seed = static function ( string $marker_visibility = '' ): array {
	$result      = ( new ArtifactCompiler() )->compile(
		array(
			'entrypoint' => 'index.html',
			'files'      => array( 'index.html' => file_get_contents( __DIR__ . '/fixtures/form-label-visibility-hidden.html' ) ),
		)
	)->toArray();
	$plan        = $result['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$validated   = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan ) ) );
	foreach ( $validated['forms'][0]['presentation_graph']['controls'] as &$control ) {
		if ( 1 !== $control['index'] ) {
			continue;
		}
		$facts = array( 'label' => 'hidden' ) + ( '' === $marker_visibility ? array() : array( 'required_marker' => $marker_visibility ) );
		foreach ( $facts as $role => $value ) {
			if ( ! isset( $control[ $role ]['styles']['visibility'] ) ) {
				$control[ $role ]['styles']['visibility'] = $value;
				$control[ $role ]['provenance'][]         = array(
					'source_path'   => 'inline-style',
					'source_sha256' => str_repeat( 'a', 64 ),
					'selector'      => 'label' === $role ? '.field-label.is-placeholder' : '.field-label.is-placeholder .marker',
					'condition'     => null,
					'properties'    => array( 'visibility' ),
				);
			}
		}
	}
	unset( $control );
	$muted = &$validated['forms'][0]['presentation_graph']['controls'][0]['label'];

	$muted['styles']['opacity'] = '.8';
	$muted['provenance'][]      = array(
		'source_path'   => 'inline-style',
		'source_sha256' => str_repeat( 'a', 64 ),
		'selector'      => '.field-label',
		'condition'     => null,
		'properties'    => array( 'opacity' ),
	);
	unset( $muted );
	return array( $validated, Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $validated['forms'] ) )['forms'][0] );
};

list( $validated, $row ) = $seed();
$overlay                 = $row['provider_layout_overlay_css'] ?? array();
$front                   = (string) ( $overlay['css'] ?? '' );
$editor                  = (string) ( $overlay['editor_css'] ?? '' );
$label                   = static fn( int $index ): string => '__label-' . $index;
$rule                    = static function ( string $css, string $pattern ): bool {
	return 1 === preg_match( $pattern, $css );
};
$checks = array(
	'fixture validates'                        => empty( $validated['errors'] ) && 'mapped' === $row['status'],
	'hidden label keeps its marker'            => 2 === substr_count( $row['block_markup'], '"requiredText":"*"' ),
	'hidden label is unpainted'                => $rule( $front, '/' . preg_quote( $label( 1 ), '/' ) . '\{[^}]*visibility:hidden/' ),
	'hidden label keeps its zero height'       => $rule( $front, '/' . preg_quote( $label( 1 ), '/' ) . '\{[^}]*height:0/' ),
	'visible label stays painted'              => ! $rule( $front, '/' . preg_quote( $label( 0 ), '/' ) . '[^{]*\{[^}]*visibility:/' ),
	'marker inherits its label visibility'     => ! $rule( $front, '/' . preg_quote( $label( 1 ), '/' ) . ' > \.grunion-label-required\{[^}]*visibility:/' ),
	'editor keeps the hidden label editable'   => '' !== $editor && ! str_contains( $editor, 'visibility:' ),
	'muted label keeps its opacity'            => $rule( $front, '/' . preg_quote( $label( 0 ), '/' ) . '\{[^}]*opacity:\.8/' ),
	'editor shows the muted label in full'     => ! $rule( $editor, '/' . preg_quote( $label( 0 ), '/' ) . '[^{]*\{[^}]*opacity:/' ),
	'no provider structure mismatch for label' => ! str_contains( (string) wp_json_encode( $row ), 'provider_structure_mismatch' ),
);

list( , $marked ) = $seed( 'visible' );
$marked_front     = (string) ( $marked['provider_layout_overlay_css']['css'] ?? '' );
$checks['a marker shown inside a hidden label keeps its own visibility'] = $rule( $marked_front, '/' . preg_quote( $label( 1 ), '/' ) . ' > \.grunion-label-required\{[^}]*visibility:visible/' );

$failures = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
foreach ( $failures as $failure ) {
	fwrite( STDERR, 'FAIL: ' . $failure . "\n" );
}
echo count( $checks ) . ' checks, ' . count( $failures ) . " failures\n";
exit( empty( $failures ) ? 0 : 1 );
