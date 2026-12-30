<?php
/**
 * A consent checkbox drawn by its label keeps one source box on the editable provider field.
 *
 * Source shape (a review form): a padded, filled `<label>`
 * wraps a hidden native checkbox, a sibling `<span>` that draws the 17px box
 * (filled when the input is checked), and the consent text. The producer's
 * field-box shell carries the label classes around the provider field, so
 * the label box is painted once there; the provider choice wrap only lays
 * the input beside its text, and the provider field draws no second fill.
 * When the producer reports the hidden input's visual proxy (the span's
 * resolved box and its checked paint), the provider checkbox input is drawn
 * as that box, and the span's reported checkmark glyph is painted as a
 * centred SVG image on the checked input; nothing is re-derived from source CSS.
 */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( $wp_root );
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once __DIR__ . '/fixtures/form-jetpack-render.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$css   = ':root{--gold-light:#d1b879;--ink:#121210}'
	. '.review-form{display:grid;gap:12px}'
	. '.review-form label{flex-direction:column;display:flex;position:relative}'
	. '.review-consent{color:#ffffff80;cursor:pointer;background:#ffffff09;align-items:flex-start;gap:9px;margin:17px 0;padding:12px;font-size:8px;line-height:1.55;flex-direction:row!important}'
	. '.review-consent input{opacity:0;position:absolute}'
	. '.review-consent>span{border:1px solid #ffffff40;flex:none;place-items:center;width:17px;height:17px;display:grid;color:#0000!important;margin:0!important}'
	. '.review-consent input:checked+span{background:var(--gold-light);border-color:var(--gold-light);color:var(--ink)!important}';
$check = '<svg aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="m5 12 4 4L19 6"></path></svg>';
$html  = '<style>' . $css . '</style><main><form class="review-form" method="post" action="/review">'
	. '<label>Name<input type="text" name="name" required></label>'
	. '<label class="review-consent"><input type="checkbox" required name="consent" value="yes"><span>' . $check . '</span>I agree to publication.</label>'
	. '<button type="submit">Send</button></form></main>';

$compiled = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray();
$form     = $compiled['fallbacks'][0] ?? array();
$valid    = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => array( $form ) ) );
$row      = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $valid['forms'] ?? array() ) )['forms'][0] ?? array();
$markup   = (string) ( $row['block_markup'] ?? '' );
$front    = (string) ( $row['provider_layout_overlay_css']['css'] ?? '' );
$editor   = (string) ( $row['provider_layout_overlay_css']['editor_css'] ?? '' );
preg_match( '/<div class="wp-block-jetpack-contact-form (ssi-form-[a-z0-9-]+)"/', $markup, $scope_class );
$scope_name = $scope_class[1] ?? '';
$scope      = '.' . $scope_name;
$prefix     = $scope . $scope . ' ';
$editor_pre = '.editor-styles-wrapper ' . $prefix;
$label      = '.' . Static_Site_Importer_Form_Presentation::layout_node_class( $scope_name, 'label-1' );
// The layout hook of control 1 is its field block's class; the option block carries the control hook.
$field      = '.' . Static_Site_Importer_Form_Presentation::layout_node_class( $scope_name, 'control-1' );
$control    = str_replace( '__field-1', '__control-1', substr( $field, 1 ) );
$option     = '.ssi-source-choice-label--' . substr( $label, 1 );

/** Declarations of every overlay rule addressing exactly `$selector`. */
$rule = static function ( string $css, string $selector ): array {
	preg_match_all( '/(?:^|\})\s*' . preg_quote( $selector, '/' ) . '\{([^}]*)\}/m', $css, $matches );
	return array_map( static fn( string $declaration ): string => str_replace( '!important', '', $declaration ), array_merge( ...array_map( static fn( string $body ): array => explode( ';', $body ), $matches[1] ) ) );
};
$carries = static fn( array $declarations, array $expected ): bool => array() === array_diff( $expected, $declarations );
$paints  = static fn( array $declarations ): array => preg_grep( '/^(?:background|background-color|padding|margin|border)(?:-[a-z-]+)?:(?!0$|transparent$)/', $declarations );

// The producer's facts, read as reported: the test asserts their transport, not their derivation.
$facts   = array_column( $form['presentation_graph']['controls'] ?? array(), null, 'index' )[1] ?? array();
$proxy   = $facts['control_proxy']['styles'] ?? null;
$checked = current( array_filter( $form['presentation_graph']['variants'] ?? array(), static fn( array $variant ): bool => 'control_proxy' === ( $variant['role'] ?? null ) && 1 === ( $variant['index'] ?? null ) ) );
$decl    = static fn( array $styles ): array => array_map( static fn( string $key, string $value ): string => str_replace( '_', '-', $key ) . ':' . $value, array_keys( $styles ), $styles );

$blocks   = ssi_role_box_parse_blocks( $markup );
$rendered = isset( $blocks[0] ) ? ssi_role_box_render_form( $blocks[0] ) : '';

$front_input  = $rule( $front, $prefix . 'input.' . $control );
$editor_input = $rule( $editor, $editor_pre . '.' . $control . ' > input.jetpack-field-option__checkbox' );
$native       = "<div class='grunion-field-checkbox-wrap grunion-field-wrap'><div class='contact-form__checkbox-wrap'><input type='checkbox' class='checkbox'/><label class='grunion-field-label checkbox'>Yes</label><div class='clear-form'></div></div></div>";
$checks       = array(
	'producer manifest validates'                => array() === ( $valid['errors'] ?? array() ),
	'overlay is admitted'                        => null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $row['provider_layout_overlay_css'] ?? null ),
	'consent stays one editable checkbox field'  => 'mapped' === ( $row['status'] ?? null ) && 1 === substr_count( $markup, '<!-- wp:jetpack/field-checkbox ' ) && str_contains( $markup, '"label":"I agree to publication.","isStandalone":true' ) && ! str_contains( $markup, 'wp:core/html' ) && ! str_contains( $markup, 'wp:html' ),
	'the field-box shell carries the source label box' => (bool) preg_match( '/<!-- wp:group \{"className":"review-consent [^"]*"\} -->\s*<div class="wp-block-group review-consent [^"]*">\s*<!-- wp:jetpack\/field-checkbox /', $markup ),
	// One inset row: the choice wrap lays the input beside its text and paints no second box.
	'choice wrap keeps the label arrangement'    => $carries( $rule( $front, $prefix . $label ), array( 'display:flex', 'flex-direction:row', 'gap:9px', 'align-items:flex-start' ) )
		&& $carries( $rule( $editor, $editor_pre . $option ), array( 'display:flex', 'flex-direction:row', 'gap:9px' ) ),
	'choice wrap paints no second label box'     => array() === $paints( $rule( $front, $prefix . $label ) ) && array() === $paints( $rule( $editor, $editor_pre . $option ) )
		&& $carries( $rule( $front, $prefix . $label ), array( 'margin:0', 'padding:0', 'background:transparent' ) ),
	'provider field draws no container fill'     => ! str_contains( $front, $prefix . $field . '{' ) && ! str_contains( $editor, $editor_pre . $field ),
	'shell-painted label box is no receipt loss' => array() === array_filter( $row['computed_layout_receipt']['losses'] ?? array(), static fn( array $loss ): bool => 'control_container_unsupported' === ( $loss['reason_code'] ?? null ) ),
	'label text keeps its typography'            => $carries( $rule( $front, $prefix . $label . ' > label' ), array( 'color:#ffffff80', 'font-size:8px', 'line-height:1.55' ) ),
	// An empty clearing item would take a second 9px gap in the flex row.
	'choice row holds only its box and text'     => 1 === preg_match( '/<div class="contact-form__checkbox-wrap [^>]*>\s*<input\b[^>]*>\s*<label\b[^>]*>[^<]*(?:<span\b[^>]*>[^<]*<\/span>)?\s*<\/label>\s*<\/div>/', $rendered ),
	'a field that was not imported is untouched' => str_contains( Static_Site_Importer_Provider_Form_Runtime_V1::project_wrapper_classes( $native ), "<div class='clear-form'></div>" ),
	'rendered choice wrap carries the label hook' => str_contains( $rendered, '<div class="contact-form__checkbox-wrap ' . substr( $label, 1 ) . '"' ),
);
if ( is_array( $proxy ) ) {
	// The input is drawn as the reported proxy box, released from the hiding its source class matches.
	$box                                           = array( 'appearance:none', 'opacity:1', 'position:relative', 'inset:auto', 'transform:none', 'border-radius:0', ...$decl( $proxy ) );
	$checks['producer reports the proxy box']      = '17px' === ( $proxy['width'] ?? null ) && '1px solid #ffffff40' === ( $proxy['border'] ?? null ) && is_array( $checked );
	$checks['provider input is drawn as the box']  = $carries( $front_input, $box ) && $carries( $editor_input, $box );
	// Jetpack's editor sizes its checkbox `1em !important`; the editor box outranks it.
	$checks['editor box outranks the provider size'] = (bool) preg_match( '/' . preg_quote( $editor_pre . '.' . $control . ' > input.jetpack-field-option__checkbox{', '/' ) . '[^}]*width:17px!important/', $editor );
	$checks['checked input takes the checked paint'] = is_array( $checked ) && $carries( $rule( $front, $prefix . 'input.' . $control . ':checked' ), $decl( $checked['style_patch'] ) );
	// The proxy's checkmark: painted as the reported glyph, in its reported
	// checked colour and size, only on the checked input when hidden at rest.
	$glyph = $facts['control_proxy']['glyph'] ?? null;
	if ( is_array( $glyph ) ) {
		$image = 'background-image:url("data:image/svg+xml,' . rawurlencode( str_ireplace( 'currentColor', (string) $glyph['checked']['color'], $glyph['markup'] ) ) . '")';
		$mark  = array( $image, 'background-position:center', 'background-repeat:no-repeat', 'background-size:' . $glyph['width'] . ' ' . $glyph['height'] );
		$on    = $rule( $front, $prefix . 'input.' . $control . ':checked' );
		$checks['producer reports the checkmark glyph']   = false === $glyph['rest']['visible'] && true === $glyph['checked']['visible'] && '#121210' === $glyph['checked']['color'] && '14px' === $glyph['width'];
		$checks['checked input paints the checkmark']     = $carries( $on, $mark ) && str_contains( $image, rawurlencode( 'stroke="#121210"' ) );
		// The checked `background` shorthand comes first, so it cannot reset the image.
		$checks['checkmark follows the checked fill']     = array_search( $image, $on, true ) > array_search( 'background:#d1b879', $on, true );
		$checks['resting input paints no checkmark']      = ! preg_grep( '/^background-image:url/', $front_input ) && ! preg_grep( '/^background-image:url/', $editor_input );
		$checks['editor checked input paints the checkmark'] = (bool) preg_match( '/' . preg_quote( $editor_pre . '.' . $control . ' > input.jetpack-field-option__checkbox:checked', '/' ) . '[^{]*\{[^}]*' . preg_quote( $image, '/' ) . '/', $editor );
	}
} else {
	// Never re-derived: an engine that reports no proxy draws no box.
	$checks['no proxy box without producer facts'] = ! in_array( 'appearance:none', $front_input, true ) && ! preg_grep( '/^(?:width|height):17px$/', $front_input ) && ! str_contains( $front, ':checked' );
}

$failed = array_keys( array_filter( $checks, static fn( bool $passed ): bool => ! $passed ) );
foreach ( $failed as $name ) {
	fwrite( STDERR, "FAIL: {$name}\n" );
}
if ( $failed ) {
	fwrite( STDERR, json_encode( array( 'status' => $row['status'] ?? null, 'errors' => $valid['errors'] ?? null ), JSON_PRETTY_PRINT ) . "\n" . substr( $markup, 0, 2500 ) . "\n---\n" . $front . "\n---\n" . $editor . "\n" );
	exit( 1 );
}
echo 'consent checkbox presentation: ok (' . ( is_array( $proxy ) ? 'proxy box drawn' . ( isset( $facts['control_proxy']['glyph'] ) ? ' with checkmark' : '' ) : 'engine reports no choice proxy' ) . ")\n";
