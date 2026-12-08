<?php
/**
 * A country-selector phone field's plain text colour is its
 * `jetpack/phone-input` block's own colour setting. Jetpack renders that
 * setting on the phone shell, whose country trigger (the prefix text) and
 * number input inherit it, so the editor's colour control repaints the whole
 * field. The overlay no longer states the colour with `!important` on the
 * shell or the number input; a colour a responsive rule restates stays
 * imported CSS.
 */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( $wp_root );
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once __DIR__ . '/fixtures/form-jetpack-render.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$seed = static function ( string $css ): array {
	$html   = '<!doctype html><html><head><style>'
		. '.field-label{color:#eaea9e}.frame{display:flex;align-items:center;border:1px solid #eaea9e}'
		. '.prefix{display:flex;align-items:center;color:#b4b875}.flag{border:0;background:transparent}'
		. $css
		. '</style></head><body><main><form class="contact" action="/thanks" method="post">'
		. '<div class="field"><label class="field-label" for="name">Name</label><input class="field-input" id="name" name="name" type="text"></div>'
		. '<div class="field"><label class="field-label" for="phone">Phone</label><div class="frame"><span class="prefix"><button type="button" class="flag" aria-label="Select a country code" aria-haspopup="listbox">+1</button></span><input class="field-input" id="phone" name="phone" type="tel"></div></div>'
		. '<button type="submit">Send</button>'
		. '</form></main></body></html>';
	$result = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray();
	$plan   = $result['source_reports']['wordpress_site_plan'];
	$forms  = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$valid  = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $forms['payload']['entities'], $plan ) ) );
	$row    = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $valid['forms'] ) )['forms'][0];
	$markup = (string) $row['block_markup'];
	preg_match( '/<!-- wp:jetpack\/phone-input (\{.*?\}) \/?-->/', $markup, $input );
	$rendered = ssi_role_box_render_form( ssi_role_box_parse_blocks( $markup )[0] ?? array() );
	preg_match( '/<div class="(jetpack-field__input-phone-wrapper [^"]*)" style="([^"]*)"/', $rendered, $shell );
	$overlay = $row['provider_layout_overlay_css'];
	return array(
		'status'   => $row['status'],
		'errors'   => $valid['errors'],
		'selector' => str_contains( $markup, '"showCountrySelector":true' ),
		'input'    => json_decode( $input[1] ?? '{}', true ),
		'shell'    => array( 'class' => $shell[1] ?? '', 'style' => $shell[2] ?? '' ),
		'prefix'   => str_contains( $rendered, 'jetpack-combobox-selected' ),
		'front'    => (string) ( $overlay['css'] ?? '' ),
		'editor'   => (string) ( $overlay['editor_css'] ?? '' ),
	);
};
// The declarations of a phone destination's rules outside any media query.
$rule = static function ( string $css, string $part ): string {
	$css = (string) preg_replace( '/@media[^{]*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}/', '', $css );
	preg_match_all( '/([^{}]*)\{([^}]*)\}/', $css, $found, PREG_SET_ORDER );
	$found = array_filter( $found, static fn( array $row ): bool => (bool) preg_match( '/__control-\d+--' . $part . '-destination-' . $part . '(?::not\(\.has-text-color\))?(?:,|$)/', trim( $row[1] ) ) );
	return implode( ';', array_column( $found, 2 ) );
};
// In the editor every phone destination class sits on the phone input block,
// which also saves the colour: a colour rule naming any of them must yield to
// that block's `has-text-color`, on either stylesheet (both load there).
$unguarded = static function ( string $css ): array {
	preg_match_all( '/([^{}]*__control-\d+--(?:shell|primary|prefix)-destination-(?:shell|primary|prefix)[^{}]*)\{([^}]*)\}/', $css, $found, PREG_SET_ORDER );
	return array_values( array_filter( array_map( static fn( array $row ): string => preg_match( '/(?<![-\w])color:/', $row[2] ) && ! str_contains( $row[1], ':not(.has-text-color)' ) ? trim( $row[1] ) : '', $found ) ) );
};
$literal = static fn( string $declarations ): bool => (bool) preg_match( '/(?<![-\w])color:(?!inherit)/', $declarations );

$plain      = $seed( '.field-input{color:#eaea9e;background:transparent;border:0;font-size:16px}' );
$hover      = $seed( '.field-input{color:#eaea9e;background:transparent;border:0}.frame:hover .field-input{color:#ffffff}' );
$responsive = $seed( '.field-input{color:#eaea9e;background:transparent;border:0}@media (max-width:600px){.field-input{color:#000000}}' );
if ( in_array( '--json', $argv, true ) ) {
	echo json_encode( compact( 'plain', 'hover', 'responsive' ), JSON_PRETTY_PRINT );
	exit;
}
$checks = array(
	'plain fixture maps a country-selector phone'          => 'mapped' === $plain['status'] && empty( $plain['errors'] ) && $plain['selector'] && $plain['prefix'],
	'plain phone colour is the phone input block colour'   => '#eaea9e' === ( $plain['input']['style']['color']['text'] ?? null ),
	'rendered phone shell owns the colour natively'        => str_contains( ' ' . $plain['shell']['class'] . ' ', ' has-text-color ' ) && str_contains( $plain['shell']['style'], 'color:#eaea9e' ),
	'phone shell overlay states no colour'                 => ! $literal( $rule( $plain['front'], 'shell' ) ) && ! str_contains( $rule( $plain['front'], 'shell' ), 'color:' ),
	'number input follows the shell on the front end'      => str_contains( $rule( $plain['front'], 'primary' ), 'color:inherit!important' ) && ! $literal( $rule( $plain['front'], 'primary' ) ),
	'number input follows the block colour in the editor'  => ! $literal( $rule( $plain['editor'], 'primary' ) ),
	'country prefix inherits the shell colour'             => str_contains( $rule( $plain['front'], 'prefix' ), 'color:inherit!important' ),
	'no phone colour rule outranks the saved block colour' => array() === $unguarded( $plain['front'] ) && array() === $unguarded( $plain['editor'] ),
	'other phone paint stays imported CSS'                 => str_contains( $rule( $plain['front'], 'shell' ), 'font-size:16px!important' ),
	'unrendered hover colour does not keep it imported'    => '#eaea9e' === ( $hover['input']['style']['color']['text'] ?? null ) && ! $literal( $rule( $hover['front'], 'shell' ) ),
	'responsive phone colour stays imported CSS'           => 'mapped' === $responsive['status'] && ! isset( $responsive['input']['style']['color'] ) && str_contains( $rule( $responsive['front'], 'shell' ), 'color:#eaea9e!important' ),
);
$failures = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
foreach ( $failures as $failure ) {
	fwrite( STDERR, 'FAIL: ' . $failure . "\n" );
}
echo count( $checks ) . ' checks, ' . count( $failures ) . " failures\n";
exit( $failures ? 1 : 0 );
