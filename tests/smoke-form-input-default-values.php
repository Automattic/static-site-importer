<?php
/** A typed input's authored value and an empty date field stay visible on the provider field. */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( $wp_root );
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$result      = ( new ArtifactCompiler() )->compile( array(
	'entrypoint' => 'index.html',
	'files'      => array( 'index.html' => file_get_contents( __DIR__ . '/fixtures/form-input-default-values.html' ) ),
) )->toArray();
$plan        = $result['source_reports']['wordpress_site_plan'];
$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
$validated   = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan ) ) );
$row         = Static_Site_Importer_Form_Seeder::seed( $validated )['forms'][0] ?? array();
$fields      = array();
$collect     = static function ( array $blocks ) use ( &$collect, &$fields ): void {
	foreach ( $blocks as $block ) {
		if ( str_starts_with( (string) $block['blockName'], 'jetpack/field-' ) ) {
			$fields[] = $block;
		}
		$collect( $block['innerBlocks'] );
	}
};
$collect( parse_blocks( $row['block_markup'] ?? '' ) );
$default = static fn( int $index ): ?string => $fields[ $index ]['attrs']['defaultValue'] ?? null;
$input   = static function ( int $index ) use ( $fields ): array {
	foreach ( $fields[ $index ]['innerBlocks'] ?? array() as $inner ) {
		if ( 'jetpack/input' === $inner['blockName'] ) {
			return $inner['attrs'];
		}
	}
	return array();
};

$checks = array(
	'form maps'                                    => 'mapped' === ( $row['status'] ?? null ) && 7 === count( $fields ),
	'number keeps its authored value'              => 'jetpack/field-number' === $fields[2]['blockName'] && '2' === $default( 2 ),
	'number keeps its bounds'                      => 1 === ( $input( 2 )['min'] ?? null ) && 30 === ( $input( 2 )['max'] ?? null ),
	'text keeps its authored value'                => 'Guest name' === $default( 3 ),
	'email keeps its authored value'               => 'guest@example.com' === $default( 4 ),
	'url keeps its authored value'                 => 'https://example.com/' === $default( 5 ),
	'date keeps its authored value'                => 'jetpack/field-date' === $fields[1]['blockName'] && '2030-01-15' === $default( 1 ),
	'empty date gets no invented value'            => null === $default( 0 ),
	'empty date shows the picker format'           => 'YYYY-MM-DD' === ( $input( 0 )['placeholder'] ?? null ),
	'textarea without text has no default'         => null === $default( 6 ),
);
$failures = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
foreach ( $failures as $failure ) {
	fwrite( STDERR, 'FAIL: ' . $failure . "\n" );
}
echo count( $checks ) . ' checks, ' . count( $failures ) . " failures\n";
exit( empty( $failures ) ? 0 : 1 );
