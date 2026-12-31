<?php
/**
 * A field label's, a choice's and a submit's plain text colour are the provider blocks'
 * own colour settings, so the editor's colour controls change them. A colour
 * a state rule, a responsive rule or a conditional fact still paints stays
 * imported CSS, and imported submit paint yields to a saved text colour.
 */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$seed = static function ( string $css, array $args = array() ): array {
	$html   = '<!doctype html><html><head><style>' . $css . '</style></head><body><main><form class="contact" action="/thanks" method="post">'
		. '<div class="field"><label class="field-label" for="name">Name</label><input class="field-input" id="name" name="name" type="text"></div>'
		. '<div class="field"><label class="field-label" for="email">Email</label><input class="field-input" id="email" name="email" type="email" required></div>'
		. '<button class="send" type="submit"><span class="send-caption">Send</span></button>'
		. '</form></main></body></html>';
	$result = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray();
	$plan   = $result['source_reports']['wordpress_site_plan'];
	$forms  = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$valid  = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $forms['payload']['entities'], $plan ) ) );
	$row    = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $valid['forms'] ), $args )['forms'][0];
	preg_match_all( '/<!-- wp:jetpack\/label (\{.*?\}) \/?-->/', $row['block_markup'], $found );
	$labels = array_map( static fn( string $json ): array => (array) json_decode( $json, true ), $found[1] );
	preg_match( '/<!-- wp:(?:core\/)?button (\{.*?\}) -->/', $row['block_markup'], $button );
	preg_match( '/<button type="submit" class="([^"]*)"(?: style="([^"]*)")?>/', $row['block_markup'], $link );
	$overlay = $row['provider_layout_overlay_css'];
	return array(
		'status'  => $row['status'],
		'errors'  => $valid['errors'],
		'labels'  => $labels,
		'button'  => json_decode( $button[1] ?? '{}', true ),
		'link'    => array( 'class' => $link[1] ?? '', 'style' => $link[2] ?? '' ),
		'front'   => (string) ( $overlay['css'] ?? '' ),
		'editor'  => (string) ( $overlay['editor_css'] ?? '' ),
	);
};
// A colour declaration in a rule that addresses the label hooks or submit link.
$label_color = static fn( string $css ): bool => (bool) preg_match( '/__label-\d+(?:\s*>\s*label)?(?:, [^{]+)?\{[^}]*(?<![-\w])color:/', $css );
$link_color  = static fn( string $css, string $guard = '' ): bool => (bool) preg_match( '/__control-\d+ > \.wp-block-button__link' . preg_quote( $guard, '/' ) . '(?: > span)?\{[^}]*(?<![-\w])color:/', $css );

$plain = $seed( '.field-label{color:#eaea9e;font-weight:700}.field-input{color:#eaea9e;background:#515b2a}.send{color:rgb(81,91,42);background:#eaea9e}' );
// The planned theme's palette names the label colour under another spelling.
$preset = $seed( '.field-label{color:#eaea9e}.send{color:#515b2a;background:#eaea9e}', array( 'theme_palette' => array( array( 'slug' => 'ink', 'color' => '#0b0b0b' ), array( 'slug' => 'butter', 'color' => '#EAEA9E' ) ) ) );
$state = $seed( '.field-label{color:#eaea9e}.field-label:hover{color:#ffffff}@media (max-width:600px){.field-label{color:#000000}}.send{color:#515b2a;background:#eaea9e}.send:hover{color:#ffffff}' );
// A capture with a copy of its styles per device states one colour again at each width.
$restated = $seed( '.field-label{color:#eaea9e}.send{color:#515b2a;background:#eaea9e}@media (max-width:600px){.field-label{color:#eaea9e}.send{color:rgb(81,91,42);background:#eaea9e}}' );
// A state rule only keeps the colour in CSS when it can change that colour.
$hover_color = static fn( string $hover ): ?string => $seed( ':root{--ink:#515b2a}.send{color:#515b2a;background:#eaea9e}.send:hover{' . $hover . '}' )['button']['style']['color']['text'] ?? null;
// Each choice of a group, and a checkbox on its own, is a provider option with its own colour setting.
$choices = static function ( string $css ): array {
	$html   = '<!doctype html><html><head><style>.choice{color:#223344}' . $css . '</style></head><body><main><form action="/thanks" method="post"><label for="name">Name</label><input id="name" name="name" type="text">'
		. '<fieldset><legend>Size</legend><div><label class="choice"><input type="radio" name="size" value="s"> Small</label></div><div><label class="choice"><input type="radio" name="size" value="l"> Large</label></div></fieldset>'
		. '<label class="choice"><input type="checkbox" name="gift"> Gift wrap</label><button type="submit">Send</button></form></main></body></html>';
	$result = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray();
	$plan   = $result['source_reports']['wordpress_site_plan'];
	$forms  = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$valid  = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $forms['payload']['entities'], $plan ) ) );
	$row    = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $valid['forms'] ) )['forms'][0];
	preg_match_all( '/<!-- wp:jetpack\/option (\{.*?\}) \/?-->/', $row['block_markup'], $found );
	$css    = ( $row['provider_layout_overlay_css']['css'] ?? '' ) . ( $row['provider_layout_overlay_css']['editor_css'] ?? '' );
	return array(
		'status'  => $row['status'],
		'colors'  => array_column( array_map( static fn( string $json ): array => array( json_decode( $json, true )['label'], json_decode( $json, true )['style']['color']['text'] ?? null ), $found[1] ), 1, 0 ),
		'overlay' => (bool) preg_match( '/(?<![-\w])color:(?:#223344|rgb\(34, ?51, ?68\))/', $css ),
	);
};
$options       = $choices( '' );
$hover_options = $choices( '.choice:hover{color:#ffffff}' );
if ( in_array( '--json', $argv, true ) ) {
	echo json_encode( compact( 'plain', 'preset', 'state', 'options', 'hover_options' ), JSON_PRETTY_PRINT );
	exit;
}
$checks = array(
	'plain fixture maps'                                => 'mapped' === $plain['status'] && empty( $plain['errors'] ) && 2 === count( $plain['labels'] ),
	'plain label colour is the label block colour'      => array( '#eaea9e', '#eaea9e' ) === array_map( static fn( array $attrs ): ?string => $attrs['style']['color']['text'] ?? null, $plain['labels'] ),
	'plain label colour leaves the front overlay'       => ! $label_color( $plain['front'] ),
	'plain label colour leaves the editor overlay'      => ! $label_color( $plain['editor'] ),
	'plain submit colour is the button block colour'    => '#515b2a' === ( $plain['button']['style']['color']['text'] ?? null ),
	'plain submit link saves core colour markup'        => str_contains( ' ' . $plain['link']['class'] . ' ', ' has-text-color ' ) && 'color:#515b2a' === $plain['link']['style'],
	'plain submit colour leaves both overlays'          => ! $link_color( $plain['front'] ) && ! $link_color( $plain['editor'] ),
	'palette label colour is the preset slug'           => array( 'butter', 'butter' ) === array_map( static fn( array $attrs ): ?string => $attrs['textColor'] ?? null, $preset['labels'] ) && array( null, null ) === array_map( static fn( array $attrs ): ?string => $attrs['style']['color']['text'] ?? null, $preset['labels'] ),
	'palette label colour leaves the front overlay'     => ! $label_color( $preset['front'] ),
	'state fixture maps'                                => 'mapped' === $state['status'] && empty( $state['errors'] ) && 2 === count( $state['labels'] ),
	'responsive label colour stays imported CSS'        => array( null, null ) === array_map( static fn( array $attrs ): ?string => $attrs['style']['color']['text'] ?? null, $state['labels'] ) && $label_color( $state['front'] ),
	'a colour a responsive rule repeats is native'      => array( '#eaea9e', '#eaea9e' ) === array_map( static fn( array $attrs ): ?string => $attrs['style']['color']['text'] ?? null, $restated['labels'] ) && '#515b2a' === ( $restated['button']['style']['color']['text'] ?? null ),
	'a repeated native colour leaves both overlays'     => ! $label_color( $restated['front'] ) && ! $label_color( $restated['editor'] ) && ! $link_color( $restated['front'] ) && ! $link_color( $restated['editor'] ),
	'hover-painted submit colour stays imported CSS'    => ! isset( $state['button']['style']['color'] ) && ! str_contains( $state['link']['class'], 'has-text-color' ),
	'a hover that only repaints the box keeps the colour' => '#515b2a' === $hover_color( 'background:#ffffff;border-color:#000000' ),
	'a hover that can recolour the text does not'       => array( null, null, null ) === array_map( $hover_color, array( 'background:#ffffff;color:#000000', 'background:#ffffff;all:unset', 'background:#ffffff;--ink:#000000' ) ),
	'each choice colour is the option block colour'     => 'mapped' === $options['status'] && array( 'Small' => '#223344', 'Large' => '#223344', 'Gift wrap' => '#223344' ) === $options['colors'],
	'choice colours leave both overlays'                => ! $options['overlay'],
	'hover-painted group choice colours stay imported CSS' => array( null, null ) === array( $hover_options['colors']['Small'], $hover_options['colors']['Large'] ) && $hover_options['overlay'],
	'imported submit paint yields to a saved colour'    => $link_color( $state['editor'], ':not(.has-text-color)' ) && ! $link_color( $state['editor'] ),
);
$failures = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
foreach ( $failures as $failure ) {
	fwrite( STDERR, 'FAIL: ' . $failure . "\n" );
}
echo count( $checks ) . ' checks, ' . count( $failures ) . " failures\n";
exit( $failures ? 1 : 0 );
