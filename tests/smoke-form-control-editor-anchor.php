<?php
/**
 * A provider form control keeps the source rules for the control it replaces.
 *
 * Jetpack owns each input's id, so a captured textarea height reaches the
 * provider input only through a class it wears: the id's editor-anchor class or
 * the authored class, whichever the compiler's rule uses.
 *
 * Run from the repository root:
 *   php tests/smoke-form-control-editor-anchor.php
 */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( $wp_root );
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$document = static fn( string $device ): string => '<div data-blocks-engine-capture-device-document="' . $device . '"><main><form data-x-submit="send"><label for="name_1">Name</label><input id="name_1" type="text"><div class="box"><label for="textarea_1">Message</label><textarea id="textarea_1" class="ta" rows="2"></textarea></div><button type="submit">Send</button></form></main></div>';
$scope    = static fn( string $device ): string => ':where([data-blocks-engine-capture-device-document="' . $device . '"])';
$html     = '<!doctype html><html><head>'
	. '<style data-blocks-engine-capture-device-style="desktop">' . $scope( 'desktop' ) . ' .box .ta{height:86px}</style>'
	. '<style data-blocks-engine-capture-device-style="mobile">' . $scope( 'mobile' ) . ' .box .ta{height:120px}</style>'
	. '</head><body>' . $document( 'desktop' ) . $document( 'mobile' ) . '</body></html>';

$plan        = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray()['source_reports']['wordpress_site_plan'];
$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
$entities    = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
$row         = Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) ) )['forms'][0];

$input_class = '';
foreach ( parse_blocks( $row['block_markup'] ) as $block ) {
	$stack = array( $block );
	while ( $stack ) {
		$current = array_pop( $stack );
		if ( 'jetpack/input' === $current['blockName'] && 'textarea' === ( $current['attrs']['type'] ?? '' ) ) {
			$input_class = (string) ( $current['attrs']['className'] ?? '' );
		}
		array_push( $stack, ...$current['innerBlocks'] );
	}
}
$css = implode( '', array_map( static fn( array $asset ): string => is_string( $asset['content'] ?? null ) ? $asset['content'] : '', $plan['assets'] ) );

// Each height rule's subject classes, ignoring :not() guards. An id-only subject cannot reach the input.
$worn    = preg_split( '/\s+/', $input_class );
$reaches = array();
preg_match_all( '/([^{}]+)\{height:(86|120)px\}/', $css, $rules, PREG_SET_ORDER );
foreach ( $rules as $rule ) {
	$compounds = preg_split( '/[\s>+~]+/', trim( preg_replace( '/:not(\((?:[^()]++|(?1))*\))/', '', $rule[1] ) ) );
	if ( preg_match_all( '/\.([\w-]+)/', end( $compounds ), $classes ) ) {
		$reaches[ $rule[2] ][] = array() === array_diff( $classes[1], $worn );
	}
}

$checks = array(
	'form maps'                                => 'mapped' === $row['status'],
	'desktop height reaches the textarea'      => isset( $reaches['86'] ) && ! in_array( false, $reaches['86'], true ),
	'mobile height reaches the textarea'       => isset( $reaches['120'] ) && ! in_array( false, $reaches['120'], true ),
	'provider textarea wears the anchor class' => in_array( 'blocks-engine-editor-anchor-textarea_1', $worn, true ),
);
$failed = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
if ( $failed ) {
	fwrite( STDERR, 'FAIL: ' . implode( ', ', $failed ) . "\n" );
	exit( 1 );
}
echo "PASS: provider form control keeps its source height rules\n";
