<?php
/** A captioned fieldset maps its radios to one provider radio field however each option is wrapped. */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( $wp_root );
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Squarespace shape: fieldset > legend, then div.option > label > input per option.
$html = '<main><form method="post" action="/intake"><label for="n">Name</label><input id="n" name="name">'
	. '<fieldset class="field radio"><legend><div class="title"><span>Is the property occupied?</span></div></legend>'
	. '<div class="option"><label><input type="radio" name="occupied" value="Yes"><span>Yes</span></label></div>'
	. '<div class="option"><label><input type="radio" name="occupied" value="No"><span>No</span></label></div>'
	. '</fieldset><button type="submit">Send</button></form></main>';
$seed = static function ( string $html ): array {
	$plan = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray()['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$entities = Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan );
	$validated = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => $entities ) );
	return Static_Site_Importer_Form_Seeder::seed( $validated )['forms'][0];
};
$row = $seed( $html );

// No label element: a clipped input named by aria-label, a drawn circle and a separate caption.
$unlabelled = static function ( string $type, string $extra = '' ) use ( $seed ): array {
	$css = '.line{display:flex}.line input{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(1px,1px,1px,1px)}'
		. '.ring{display:flex;box-sizing:content-box;width:14px;height:14px;border:1px solid #e8a9b8;border-radius:50%;background-color:#fafaf5}.dot{width:8px;height:8px;opacity:0}';
	$options = '';
	foreach ( array( 'Half day', 'Full day' ) as $name ) {
		$options .= '<div class="option"><div class="line"><input type="' . $type . '" name="length" value="' . $name . '" aria-label="' . $name . '">'
			. '<span class="slot"><div class="ring"><div class="dot"></div></div></span><span class="caption"><div class="text">' . $name . ( 'Full day' === $name ? $extra : '' ) . '</div></span></div></div>';
	}
	return $seed( '<style>' . $css . '</style><main><form method="post"><div id="len">Visit length</div><fieldset role="' . ( 'radio' === $type ? 'radiogroup' : 'group' ) . '" aria-labelledby="len"><div class="rows">' . $options
		. '</div></fieldset><label>Name<input name="n"></label><button type="submit">Send</button></form></main>' );
};
$radio     = $unlabelled( 'radio' );
$checkbox  = $unlabelled( 'checkbox' );
$described = $unlabelled( 'radio', ' with lunch' );
$css       = $radio['provider_layout_overlay_css']['css'] ?? '';
// The option names a visitor can read in the saved content, outside the provider's own option blocks.
$leftover = static fn( array $form, string $text ): bool => str_contains( wp_strip_all_tags( $form['block_markup'] ), $text );

$checks = array(
	'form maps without skipped controls' => 'mapped' === $row['status'] && array() === $row['skipped_types'],
	'one radio field carries both options' => 1 === substr_count( $row['block_markup'], '<!-- wp:jetpack/field-radio ' ) && str_contains( $row['block_markup'], '"label":"Yes"' ) && str_contains( $row['block_markup'], '"label":"No"' ),
	'legend names the radio field' => str_contains( $row['block_markup'], 'Is the property occupied?' ),
	'unlabelled radios map to one field' => 'mapped' === $radio['status'] && 1 === substr_count( $radio['block_markup'], '<!-- wp:jetpack/field-radio ' ),
	'unlabelled radios leave no second caption' => ! $leftover( $radio, 'Half day' ) && ! $leftover( $radio, 'Full day' ),
	'unlabelled radios leave no drawn circle' => ! str_contains( $radio['block_markup'], 'ring' ),
	'the provider radio is drawn as the source circle' => 1 === preg_match( '/option-0 > input[^{}]*\{[^}]*border-radius:50%!important[^}]*height:14px!important[^}]*width:14px!important/', $css ),
	'the provider ring is not drawn over it' => 1 === preg_match( '/option-0 > input::before[^{}]*\{display:none!important\}/', $css ),
	'unlabelled checkboxes leave no second caption' => 'mapped' === $checkbox['status'] && ! $leftover( $checkbox, 'Half day' ) && ! $leftover( $checkbox, 'Full day' ),
	'text beyond the option name is kept' => $leftover( $described, 'Full day with lunch' ),
	'its sibling still leaves no second caption' => ! $leftover( $described, 'Half day' ),
);
$failed = array_keys( array_filter( $checks, static fn( bool $passed ): bool => ! $passed ) );
foreach ( $failed as $name ) fwrite( STDERR, "FAIL: {$name}\n" );
if ( $failed ) {
	fwrite( STDERR, json_encode( array( 'status' => $row['status'], 'skipped' => $row['skipped_types'] ), JSON_PRETTY_PRINT ) . "\n" . substr( $row['block_markup'] ?? '', 0, 1500 ) . "\n" );
	exit( 1 );
}
echo "fieldset radio option wrappers: ok\n";
