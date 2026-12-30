<?php
/**
 * A form can hold all its fields in one wrapper, beside an element that draws
 * its background. The page then keeps the form as a group, and the provider
 * form replaces only that wrapper, so it takes the wrapper's place in the
 * form's own row. A form the provider replaces whole keeps its own sizing.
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

$seed = static function ( string $html ): array {
	$result      = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray();
	$plan        = $result['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
	return Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) ) )['forms'][0];
};
$html  = (string) file_get_contents( __DIR__ . '/fixtures/form-child-slot.html' );
$kept  = $seed( $html );
$whole = $seed( str_replace( '<footer>', '<p>We never share your name.</p><footer>', $html ) );

// What the overlay states for the provider container, the item of the source row.
$container = static function ( array $row, string $surface ): string {
	preg_match_all( '/\.ssi-form-[a-z0-9-]+\.jetpack-contact-form-container\{([^}]*)\}|\.editor-styles-wrapper (?:\.ssi-form-[a-z0-9-]+)+\{([^}]*)\}/', (string) ( $row['provider_layout_overlay_css'][ $surface ] ?? '' ), $found );
	return implode( ';', array_filter( array_merge( $found[1], $found[2] ) ) );
};
$checks = array(
	'both forms map'                              => 'mapped' === $kept['status'] && 'mapped' === $whole['status'],
	'the wrapper inside no longer sizes itself'   => 1 === preg_match( '/__wrapper-0\{width:auto!important/', (string) $kept['provider_layout_overlay_css']['css'] ),
	'the overlay is admitted'                     => null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $kept['provider_layout_overlay_css'] ),
	'a form replaced whole takes no inner sizing' => ! str_contains( $container( $whole, 'css' ), 'flex-grow' ) && ! str_contains( $container( $whole, 'css' ), 'width' ),
);
foreach ( array( 'css', 'editor_css' ) as $surface ) {
	$checks[ "$surface: the container fills the row the wrapper filled" ] = str_contains( $container( $kept, $surface ), 'flex-grow:1' ) && str_contains( $container( $kept, $surface ), 'width:100%' );
}
foreach ( $checks as $name => $ok ) {
	if ( ! $ok ) {
		fwrite( STDERR, 'FAIL: ' . $name . "\n" );
	}
}
echo in_array( false, $checks, true ) ? '' : "smoke-form-child-slot: passed\n";
exit( in_array( false, $checks, true ) ? 1 : 0 );
