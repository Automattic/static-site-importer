<?php
/**
 * A named group holding only checkboxes is one editable multiple-choice field.
 *
 * Source shape (a booking form): each question is a fieldset of checkboxes, each
 * in its own label and each submitting under a name of its own, named by a
 * caption in another cell. The topology facts are stated here as the producer
 * contract publishes them, so the grouping does not depend on the installed
 * producer release.
 */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$choice = static fn( string $label, string $attributes = '' ): string => '<div><label><input type="checkbox" name="' . $label . '"' . $attributes . '><span>' . $label . '</span></label></div>';
/** Seed one form whose fieldset is named by `$caption`, or by nothing. */
$seed = static function ( string $fields, string $caption = 'Which days?*', array $caption_styles = array(), array $palette = array(), array $diagnostics = array() ): array {
	$html     = '<main><form method="post" action="/book"><label>Name<input type="text" name="visitor" required></label>'
		. '<div class="cell"><label id="days-caption" class="caption" for="days">Which days?<span aria-hidden="true">*</span></label></div>'
		. '<div class="cell"><fieldset id="days" class="days" aria-labelledby="days-caption">' . $fields . '</fieldset></div>'
		. '<label><input type="checkbox" name="terms" required>I accept the terms</label><button type="submit">Send</button></form></main>';
	$compiled = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray();
	$form     = $compiled['fallbacks'][0] ?? array();
	foreach ( $form['control_topology']['nodes'] ?? array() as $key => $node ) {
		if ( 'fieldset' === ( $node['tag'] ?? null ) ) {
			unset( $node['group_role'], $node['group_label'] );
			$form['control_topology']['nodes'][ $key ] = '' === $caption ? $node : $node + array( 'group_role' => 'group', 'group_label' => $caption );
		}
	}
	if ( $caption_styles ) {
		$form['presentation_graph']['group_captions'] = array( array( 'index' => 1, 'styles' => $caption_styles, 'provenance' => array() ) );
	}
	$form['presentation_graph']['diagnostics'] = array_merge( $form['presentation_graph']['diagnostics'] ?? array(), $diagnostics );
	$valid = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => array( $form ) ) );
	$row   = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $valid['forms'] ?? array() ), array( 'theme_palette' => $palette ) )['forms'][0] ?? array();
	return array( 'status' => $row['status'] ?? null, 'errors' => $valid['errors'] ?? null, 'markup' => (string) ( $row['block_markup'] ?? '' ), 'css' => (string) ( $row['provider_layout_overlay_css']['css'] ?? '' ), 'editor' => (string) ( $row['provider_layout_overlay_css']['editor_css'] ?? '' ) );
};
$groups     = static fn( array $row ): int => substr_count( $row['markup'], '<!-- wp:jetpack/field-checkbox-multiple ' );
$singles    = static fn( array $row ): int => substr_count( $row['markup'], '<!-- wp:jetpack/field-checkbox ' );
$separate   = static fn( array $row, int $count ): bool => 'mapped' === $row['status'] && 0 === $groups( $row ) && $count === $singles( $row );
$options    = $choice( 'Monday' ) . $choice( 'Tuesday', ' checked' ) . $choice( 'None' );
$grouped    = $seed( $options );
$styled     = $seed( $options, 'Which days?*', array( 'font_family' => 'Georgia, serif', 'font_size' => '14px', 'font_weight' => '400', 'line_height' => '17px' ) );
$hook       = preg_match( '/<!-- wp:jetpack\/label \{"label":"Which days\?\*","className":"[^"]*?(ssi-form__\S*label-1)\b/', $styled['markup'], $match ) ? $match[1] : 'missing';
$caption    = static fn( string $css, string $suffix ): bool => 1 === preg_match( '/\.' . $hook . $suffix . '\{[^}]*font-family:Georgia,\s*serif;font-size:14px;font-weight:400;line-height:17px/', $css );
// The caption's colour, on its block and in the rules that address it.
$label_attrs = static fn( array $row ): array => preg_match( '/<!-- wp:jetpack\/label (\{"label":"Which days\?\*".*?\}) \/?-->/', $row['markup'], $match ) ? (array) json_decode( $match[1], true ) : array();
$css_color   = static fn( array $row ): bool => 1 === preg_match( '/__label-1\b[^{}]*\{[^}]*(?<![-\w])color:/', $row['css'] . $row['editor'] );
$colored     = $seed( $options, 'Which days?*', array( 'color' => 'rgb(34,51,68)', 'font_size' => '14px' ) );
$preset      = $seed( $options, 'Which days?*', array( 'color' => 'rgb(34,51,68)', 'font_size' => '14px' ), array( array( 'slug' => 'ink', 'color' => '#223344' ) ) );
$hovered     = $seed( $options, 'Which days?*', array( 'color' => 'rgb(34,51,68)', 'font_size' => '14px' ), array(), array( 'unsupported_selector:.caption:hover' ) );
$saved_html = (string) preg_replace( '/<!--.*?-->/s', '', $grouped['markup'] );

$checks = array(
	'producer manifest validates'                      => array() === $grouped['errors'],
	'a named checkbox group is one field'              => 'mapped' === $grouped['status'] && 1 === $groups( $grouped ),
	'the caption is the field label'                   => 1 === preg_match( '/<!-- wp:jetpack\/label \{"label":"Which days\?\*","className":"caption/', $grouped['markup'] ),
	'the caption is not repeated as copy'              => ! str_contains( $saved_html, 'Which days?' ),
	'the choices are the options'                      => str_contains( $grouped['markup'], '"options":["Monday","Tuesday","None"]' ) && 3 === preg_match_all( '/<!-- wp:jetpack\/option \{"label":"(?:Monday|Tuesday|None)"/', $grouped['markup'] ),
	'the choice checked at first is the default'       => str_contains( $grouped['markup'], '"defaultValue":"Tuesday"' ),
	'the caption keeps its source type'                => 'mapped' === $styled['status'] && $caption( $styled['css'], '' ),
	'the editor caption keeps its source type'         => $caption( $styled['editor'], ' > label' ),
	'a caption without source facts gets no hook'      => ! str_contains( $grouped['markup'], 'label-1' ),
	'the caption colour is its block setting'          => '#223344' === ( $label_attrs( $colored )['style']['color']['text'] ?? null ),
	'a caption colour of the palette is its preset'    => 'ink' === ( $label_attrs( $preset )['textColor'] ?? null ) && ! isset( $label_attrs( $preset )['style'] ),
	'neither stylesheet restates the caption colour'   => ! $css_color( $colored ) && ! $css_color( $preset ) && str_contains( $colored['css'], 'font-size:14px' ),
	'a caption colour a state changes stays CSS'       => ! isset( $label_attrs( $hovered )['style'] ) && $css_color( $hovered ),
	'the caption hook is stated once'                  => 1 === substr_count( $label_attrs( $colored )['className'] ?? '', 'label-1' ),
	'a consent checkbox outside the group stays alone' => 1 === $singles( $grouped ) && str_contains( $grouped['markup'], 'I accept the terms' ),
	'an unnamed fieldset keeps its checkboxes apart'   => $separate( $seed( $options, '' ), 4 ),
	'mixed controls keep their own fields'             => $separate( $seed( '<label>City<input type="text" name="city"></label>' . $options ), 4 ),
	'a legend stays the heading of separate boxes'      => $separate( $seed( '<legend>Days</legend>' . $options, '' ), 4 ),
	'a lone checkbox stays a lone checkbox'            => $separate( $seed( $choice( 'Monday' ) ), 2 ),
	'a box required by itself stays required'          => $separate( $seed( $choice( 'Rules', ' required' ) . $choice( 'News' ) ), 3 ),
	'several defaults are all kept'                    => $separate( $seed( $choice( 'Monday', ' checked' ) . $choice( 'Tuesday', ' checked' ) ), 3 ),
);

$failed = array_keys( array_filter( $checks, static fn( bool $passed ): bool => ! $passed ) );
foreach ( $failed as $name ) {
	fwrite( STDERR, "FAIL: {$name}\n" );
}
if ( $failed ) {
	fwrite( STDERR, json_encode( $grouped['errors'] ) . "\n" . $grouped['markup'] . "\n" );
	exit( 1 );
}
echo 'Form checkbox group field: ' . count( $checks ) . " checks passed\n";
