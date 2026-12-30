<?php
/**
 * Every field label is saved with its field's `requiredIndicator`.
 *
 * Jetpack's editor copies that attribute from the field to its label on mount,
 * so a label saved with another value opens the page with unsaved changes
 * (#3279).
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';

$controls = array( array( 'textarea', 'textarea' ), array( 'select', 'select' ), array( 'input', 'file' ) );
foreach ( array( 'text', 'search', 'password', 'number', 'email', 'tel', 'phone', 'url', 'date', 'radio', 'checkbox' ) as $type ) {
	$controls[] = array( 'input', $type );
}
$labels = array(
	'visible label' => array( 'label' => 'Your answer' ),
	'hidden label'  => array( 'label' => 'Your answer', 'label_visible' => false ),
	'no label'      => array(),
);

$failures = array();
$checked  = 0;
$label_of = static function ( string $tag, string $type, array $control ): array {
	$block  = Static_Site_Importer_Form_Field_Markup::field_block_from_control( $tag, $type, $control + array( 'name' => 'answer', 'options' => array( array( 'label' => 'A', 'value' => 'a' ), array( 'label' => 'B', 'value' => 'b' ) ) ) );
	$labels = array_values( array_filter( $block['innerBlocks'], static fn( array $inner ): bool => 'jetpack/label' === $inner['name'] ) );
	return array( $block['attrs'], $labels[0]['attrs'] ?? null );
};
foreach ( $controls as list( $tag, $type ) ) {
	foreach ( $labels as $case => $facts ) {
		// Jetpack's default is true for both blocks, so an unset value is true.
		foreach ( array( 'without an indicator' => false, 'with the default indicator' => true ) as $state => $indicator ) {
			list( $field, $label ) = $label_of( $tag, $type, $facts + array( 'required' => true ) + ( $indicator ? array() : array( 'required_indicator' => false ) ) );
			++$checked;
			if ( null === $label || ( $field['requiredIndicator'] ?? true ) !== $indicator || ( $label['requiredIndicator'] ?? true ) !== $indicator ) {
				$failures[] = "$type, $case, $state";
			}
		}
	}
}

// A control without a label is named as browsers name it: by its placeholder,
// and by its submission key only when it has none.
foreach ( array( 'Your E-Mail' => array( 'placeholder' => 'Your E-Mail' ), 'contact[email]' => array( 'placeholder' => ' ' ) ) as $expected => $facts ) {
	list( , $label ) = $label_of( 'input', 'email', $facts + array( 'name' => 'contact[email]' ) );
	++$checked;
	if ( $expected !== ( $label['label'] ?? null ) || false !== ( $label['metadata']['blockVisibility'] ?? null ) ) {
		$failures[] = "unlabelled control named $expected";
	}
}

foreach ( $failures as $failure ) {
	fwrite( STDERR, "FAIL: $failure\n" );
}
echo $checked . ' checks, ' . count( $failures ) . " failures\n";
exit( $failures ? 1 : 0 );
