<?php
/**
 * A radio group whose labels paint each choice keeps that paint on the editable provider options.
 *
 * Source shape (a review form): each radio sits in its own
 * label with a star glyph, the group row lays the labels out in a line, the
 * native radio is hidden, and the label's text carrier paints the star. The
 * producer reports these as resolved presentation facts: the radio's control
 * role (paint visibility and positioning), the label role (the star's
 * typography), and the row's layout node. The provider radio field must carry
 * each fact to its own editable option, front end and editor alike, without
 * re-deriving any of them from source CSS.
 */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( $wp_root );
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once __DIR__ . '/fixtures/form-jetpack-render.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$css = '.rating-fieldset{border:0;margin:0 0 22px;padding:0;position:relative}'
	. '.rating-fieldset legend{color:#ffffff9e;font-size:8px}'
	. '.rating-input{align-items:center;gap:6px;display:flex}'
	. '.rating-input label{cursor:pointer;position:relative}'
	. '.rating-input input{opacity:0;position:absolute}'
	. '.rating-input label>span{color:#514d43;font-size:27px;line-height:1}';
$options = '';
for ( $i = 1; $i <= 5; $i++ ) {
	$options .= '<label title="' . $i . '/5"><input type="radio" required name="rating" value="' . $i . '"><span>&#9733;</span></label>';
}
$html = '<style>' . $css . '</style><main><form method="post" action="/review">'
	. '<fieldset class="rating-fieldset"><legend>Your rating</legend><div class="rating-input">' . $options . '</div></fieldset>'
	. '<label>Name<input type="text" name="name" required></label><button type="submit">Send</button></form></main>';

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

/** Declarations of the overlay rule addressing exactly `$selector`, or null. */
$rule = static function ( string $css, string $selector ): ?array {
	if ( ! preg_match( '/(?:^|\}|, )\s*' . preg_quote( $selector, '/' ) . '(?:, [^{}]*)?\{([^}]*)\}/m', $css, $match ) ) {
		return null;
	}
	return array_map( static fn( string $declaration ): string => str_replace( '!important', '', $declaration ), explode( ';', $match[1] ) );
};
$carries = static fn( ?array $declarations, array $expected ): bool => is_array( $declarations ) && array() === array_diff( $expected, $declarations );

// The producer's facts, read as reported: the test asserts their transport, not their derivation.
$facts = array();
foreach ( $form['presentation_graph']['controls'] ?? array() as $control ) {
	$facts[ $control['index'] ] = $control;
}
$paint = array_intersect_key( $facts[0]['control']['styles'] ?? array(), array_flip( array( 'opacity', 'visibility', 'clip', 'clip_path' ) ) );

$blocks   = ssi_role_box_parse_blocks( $markup );
$rendered = isset( $blocks[0] ) ? ssi_role_box_render_form( $blocks[0] ) : '';
preg_match( '/"type":"radio","className":"([^"]+)"/', $markup, $list_class );
$list_hook = $list_class[1] ?? '';

$checks = array(
	'producer manifest validates' => array() === ( $valid['errors'] ?? array() ),
	'form maps to one editable radio field' => 'mapped' === ( $row['status'] ?? null ) && 1 === substr_count( $markup, '<!-- wp:jetpack/field-radio ' ) && 5 === substr_count( $markup, '<!-- wp:jetpack/option {"label":"' ) && ! str_contains( $markup, 'wp:core/html' ),
	'producer reports the label typography and the group row' => '#514d43' === ( $facts[0]['label']['styles']['color'] ?? null ) && '27px' === ( $facts[0]['label']['styles']['font_size'] ?? null ) && '' !== $list_hook,
	'option list keeps the source row' => $carries( $rule( $front, $scope . $scope . ' .' . $list_hook ), array( 'display:flex', 'flex-direction:row', 'gap:6px', 'align-items:center' ) )
		&& $carries( $rule( $editor, '.editor-styles-wrapper ' . $scope . $scope . ' .' . $list_hook ), array( 'display:flex', 'gap:6px' ) )
		&& str_contains( $rendered, "class='grunion-radio-options wp-block-jetpack-options " . $list_hook . "'" ),
	'legend does not take the option typography' => ! preg_match( '/__label-0\{[^}]*font-size:27px/', $front ),
);
for ( $index = 0; $index < 5; $index++ ) {
	$hook        = Static_Site_Importer_Form_Presentation_Descriptor::presentation_node_class( $scope_name, $index, 'option' );
	$typography  = array( 'font-size:27px', 'line-height:1' );
	$input       = array_merge( array( 'position:absolute' ), array_map( static fn( string $key, string $value ): string => str_replace( '_', '-', $key ) . ':' . $value, array_keys( $paint ), $paint ) );
	$front_input = $rule( $front, $scope . $scope . ' .' . $hook . ' > input' );
	$checks[ "option {$index} paints the star" ] = $carries( $rule( $front, $scope . $scope . ' .' . $hook ), $typography )
		&& $carries( $rule( $editor, '.editor-styles-wrapper ' . $scope . $scope . ' .' . $hook ), $typography )
		// The option's own colour setting states the star's colour.
		&& str_contains( $markup, '"className":"' . $hook . '","style":{"color":{"text":"#514d43"}}' )
		&& str_contains( $rendered, "<label style='color:#514d43;' class='contact-form-field has-text-color " . $hook . " wp-block-jetpack-option'><input " );
	$checks[ "option {$index} input takes the reported control facts" ] = $carries( $front_input, $input )
		&& $carries( $rule( $editor, '.editor-styles-wrapper ' . $scope . $scope . ' .' . $hook . ' > input.jetpack-option__type' ), $input )
		// Never re-derived: an engine that reports no paint visibility gets none.
		&& ( array() !== $paint || ! preg_grep( '/^(?:opacity|visibility|clip|clip-path):/', (array) $front_input ) );
}

$failed = array_keys( array_filter( $checks, static fn( bool $passed ): bool => ! $passed ) );
foreach ( $failed as $name ) {
	fwrite( STDERR, "FAIL: {$name}\n" );
}
if ( $failed ) {
	fwrite( STDERR, json_encode( array( 'status' => $row['status'] ?? null, 'errors' => $valid['errors'] ?? null ), JSON_PRETTY_PRINT ) . "\n" . substr( $markup, 0, 2500 ) . "\n---\n" . $front . "\n---\n" . $editor . "\n" );
	exit( 1 );
}
echo 'radio choice control presentation: ok (' . ( array() === $paint ? 'engine reports no choice paint visibility' : 'choice paint: ' . http_build_query( $paint, '', ';' ) ) . ")\n";
