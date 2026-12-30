<?php
/**
 * A script-drawn dropdown (visible trigger, captured popup, and usually
 * a hidden native select) becomes one provider select showing what the trigger shows, and the
 * popup's option list does not stay on the page as copy.
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once __DIR__ . '/fixtures/form-jetpack-render.php';
require_once dirname( __DIR__ ) . '/vendor/automattic/blocks-engine-php-transformer/php-transformer.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$field = static fn ( string $key, string $label, string $shown, string $first, bool $native = true ): string => '<div class="field"><label>' . $label . '</label>'
	. '<button type="button" role="combobox" aria-expanded="false" data-blocks-engine-capture-listbox-trigger="' . $key . '"><span>' . $shown . '</span></button>'
	. '<div hidden data-blocks-engine-capture-listbox-panel="' . $key . '"><div class="popup" style="position:fixed;z-index:50"><div role="listbox"><div role="option"><span>' . $first . '</span></div><div role="option"><span>Phone</span></div></div></div></div>'
	. ( $native ? '<select aria-hidden="true" tabindex="-1" style="position:absolute;width:1px;height:1px;margin:-1px"><option value="first">' . $first . '</option><option value="phone">Phone</option></select>' : '' ) . '</div>';
$html  = '<main><form><label for="name">Name</label><input id="name" name="name">'
	. $field( 'a', 'Preferred Contact', 'Phone', 'Email' )
	. $field( 'b', 'Service', 'Select a service', 'Consultation' )
	. $field( 'c', 'Referrer', 'Select type', 'Hospital', false )
	. str_replace( array( '<label>Travel</label>', '<button type="button"' ), array( '<div id="travel">Travel</div>', '<button type="button" aria-label="Travel" aria-labelledby="travel"' ), $field( 'd', 'Travel', 'Choose an option', 'Bus', false ) )
	. str_replace( '<button type="button"', '<button type="button" aria-label="Meal"', $field( 'e', 'Meal', '', 'Soup', false ) )
	. str_replace( '<button type="button"', '<button type="button" aria-label="Seat"', $field( 'f', 'Seat', '', 'Aisle' ) )
	. '<label for="size">Size</label><select id="size" name="size"><option value="" selected></option><option value="s">Small</option></select>'
	. '<label for="day">Day</label><select id="day" name="day"><option value="mon">Monday</option></select>'
	. '<button type="submit">Send</button></form></main>';

$compiled = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray();
$valid    = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => array( $compiled['fallbacks'][0] ?? array() ) ) );
$markup   = (string) ( Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $valid['forms'] ?? array() ) )['forms'][0]['block_markup'] ?? '' );

$selects = array();
$collect = static function ( array $blocks ) use ( &$collect, &$selects ): void {
	foreach ( $blocks as $block ) {
		if ( 'jetpack/field-select' === $block['name'] ) {
			$input     = array_column( array_column( $block['innerBlocks'], 'attrs', 'name' ), 'placeholder' );
			$selects[] = array( $block['attrs']['options'] ?? array(), $block['attrs']['defaultValue'] ?? '', $input[0] ?? '' );
		}
		$collect( $block['innerBlocks'] ?? array() );
	}
};
$collect( ssi_role_box_parse_blocks( $markup ) );

$checks = array(
	'each dropdown is one select showing what its trigger shows' => array(
		array( array( 'Email', 'Phone' ), 'Phone', '' ),
		array( array( 'Consultation', 'Phone' ), '', 'Select a service' ),
		array( array( 'Hospital', 'Phone' ), '', 'Select type' ),
		// aria-label names this one; it still shows its own text.
		array( array( 'Bus', 'Phone' ), '', 'Choose an option' ),
		// These show nothing: a no-break space, or Jetpack prints its own prompt.
		array( array( 'Soup', 'Phone' ), '', "\u{00a0}" ),
		array( array( 'Aisle', 'Phone' ), '', "\u{00a0}" ),
		array( array( 'Small' ), '', "\u{00a0}" ),
		// A native select with no empty choice has no blank to keep.
		array( array( 'Monday' ), 'Monday', '' ),
	) === $selects,
	'the captured option lists leave the page'                   => '' !== $markup && ! str_contains( $markup, 'popup' ),
);
foreach ( $checks as $label => $passed ) {
	if ( ! $passed ) {
		fwrite( STDERR, "FAIL: {$label}\n" . json_encode( $selects ) . "\n" . $markup . "\n" );
		exit( 1 );
	}
}
echo 'OK: ' . count( $checks ) . " linked choice select checks passed.\n";
