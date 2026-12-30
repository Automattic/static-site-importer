<?php
/**
 * Regression for #4349: a phone field shows its source country trigger's
 * leading icon while no country is selected, and only when the source states one.
 *
 * With `--json` it prints the source and imported documents for
 * tests/form-phone-country-icon.test.mjs, which checks what they paint.
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once __DIR__ . '/fixtures/form-jetpack-render.php';
require_once dirname( __DIR__ ) . '/vendor/automattic/blocks-engine-php-transformer/php-transformer.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$fixture = (string) file_get_contents( __DIR__ . '/fixtures/form-phone-country-icon.html' );
$seed    = static function ( string $html ): array {
	$compiled = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray();
	$valid    = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => array( $compiled['fallbacks'][0] ?? array() ) ) );
	$row      = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $valid['forms'] ?? array() ) )['forms'][0] ?? array();
	$blocks   = ssi_role_box_parse_blocks( (string) ( $row['block_markup'] ?? '' ) );
	$overlay  = $row['provider_layout_overlay_css'] ?? array();
	return array(
		'markup'  => (string) ( $row['block_markup'] ?? '' ),
		'front'   => isset( $blocks[0] ) ? ssi_role_box_render_form( $blocks[0] ) : '',
		'css'     => (string) ( $overlay['css'] ?? '' ),
		'overlay' => $overlay,
		'row'     => (string) json_encode( $row ),
	);
};

$form = $seed( $fixture );
if ( in_array( '--json', $argv, true ) ) {
	echo json_encode( array( 'source' => $fixture, 'front' => $form['front'], 'css' => $form['css'] ) );
	exit;
}

$icon_rule = '/:has\(> \.jetpack-combobox-selected:last-child:empty\) > \.jetpack-combobox-selected:not\(:last-child\)::before\{([^}]*)\}/';
$icon      = static fn( array $form ): string => preg_match( $icon_rule, $form['css'], $match ) ? $match[1] : '';
$arrow_icon = static fn( array $form ): string => preg_match( '/ \.jetpack-combobox-trigger > \.jetpack-combobox-trigger-arrow::before\{([^}]*)\}/', $form['css'], $match ) ? $match[1] : '';
$valid     = static fn( array $form ): bool => null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $form['overlay'] );
$change    = static function ( string $from, string $to ) use ( $fixture, $seed ): array {
	if ( ! str_contains( $fixture, $from ) ) {
		throw new RuntimeException( 'The fixture no longer holds: ' . $from );
	}
	return $seed( str_replace( $from, $to, $fixture ) );
};
preg_match( '/<svg class="world".*?<\/svg>/', $fixture, $world );
preg_match( '/<svg class="open".*?<\/svg>/', $fixture, $arrow );

$checks = array(
	'the icon is drawn at the source size and colour' => str_contains( $icon( $form ), 'width:24px;height:24px;background-color:rgb(0,71,255);mask-image:url("data:image/svg+xml,' ),
	'the icon is the source drawing'                  => str_contains( rawurldecode( $icon( $form ) ), 'M2 2h20v20H2z' ),
	'the overlay stays admitted'                      => $valid( $form ),
	'the arrow is the source drawing at its size'     => str_contains( rawurldecode( $arrow_icon( $form ) ), 'M2 5l6 6 6-6' ) && str_contains( $arrow_icon( $form ), 'width:16px;height:16px;' ),
	'an arrow of several colours stays the provider\'s' => '' === $arrow_icon( $change( '<path d="M2 5l6 6 6-6"/>', '<path stroke="#111" d="M2 5l6 6"/><path stroke="#eee" d="M8 11l6-6"/>' ) ),
	'an icon with its own colour keeps it'            => str_contains( $icon( $change( 'fill="currentColor"', 'fill="#123456"' ) ), 'background-color:#123456;' ),
	'an icon without an authored size uses its own'   => str_contains( $icon( $change( '.world{width:24px;height:24px;', '.world{' ) ), 'width:20px;height:20px;' ),
	'an icon that inherits its colour still follows'  => str_contains( $icon( $change( '.world{width:24px;height:24px;color:rgb(0,71,255)}', '.world{width:24px;height:24px}.prefix button{color:inherit}' ) ), 'background-color:currentColor;' ),
);

$unchanged = array(
	'a trigger with an arrow only'     => $change( $world[0], '' ),
	'a trigger with a lone icon'       => $change( $arrow[0], '' ),
	'a trigger with a dial code'       => $change( $arrow[0], '<span>+1</span>' . $arrow[0] ),
	'a trigger with a flag drawing'    => $change( $world[0], '<svg class="world" viewBox="0 0 3 2"><path fill="#fff" d="M0 0h3v2H0z"/><circle fill="#bc002d" cx="1.5" cy="1" r=".6"/></svg>' ),
	'a phone field without a trigger'  => $seed( (string) preg_replace( '/<span class="prefix">.*?<\/span>/s', '', $fixture ) ),
);
foreach ( $unchanged as $label => $result ) {
	$checks[ $label . ' gets no icon' ] = str_contains( $result['markup'], 'jetpack/field-telephone' ) && ! str_contains( $result['css'], 'jetpack-combobox' ) && $valid( $result );
}

$large = $change( 'M2 2h20v20H2z', 'M2 2h20v20H2z' . str_repeat( 'M 2 2 z ', 900 ) );
$checks['an icon past the overlay limit is a reported loss, and the form keeps its styles'] = '' === $icon( $large ) && $valid( $large ) && str_contains( $large['row'], 'inline_svg_icon_dropped' );

$tampered = static function ( string $from, string $to ) use ( $form ): bool {
	$css     = str_replace( $from, $to, $form['css'], $count );
	$overlay = array_replace( $form['overlay'], array( 'css' => $css, 'sha256' => hash( 'sha256', $css ), 'bytes' => strlen( $css ) ) );
	return $count > 0 && null === Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $overlay );
};
$checks['an overlay with a remote mask is refused']   = $tampered( 'mask-image:url("data:image/svg+xml,', 'mask-image:url("https://example.com/' );
$checks['an overlay with an active mask is refused']  = $tampered( rawurlencode( '<path ' ), rawurlencode( '<path onload="x" ' ) );

foreach ( $checks as $label => $ok ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
}
if ( in_array( false, $checks, true ) ) {
	echo "\n--- css ---\n" . $form['css'] . "\n";
	exit( 1 );
}
echo "form phone country icon passed\n";
