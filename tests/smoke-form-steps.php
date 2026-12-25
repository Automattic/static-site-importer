<?php
/** A declared step track imports as the provider's own form steps. */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
$wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( $wp_root );
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$step_blocks = array( 'jetpack/form-step', 'jetpack/form-step-container', 'jetpack/form-step-navigation', 'jetpack/form-progress-indicator' );
$flat_blocks = $GLOBALS['ssi_jetpack_registered_form_blocks'];

$style = '*{box-sizing:border-box}.pager{overflow:hidden;width:432px;padding:16px;display:flex;flex-direction:column;gap:20px}.track{display:flex;flex-flow:row;width:100%}.page{flex:0 0 auto;width:400px;display:flex;flex-direction:column;gap:12px}.nav{display:flex;gap:8px}';
$field = static fn( string $name, string $type = 'text' ): string => '<div class="field"><label for="' . $name . '">' . ucfirst( $name ) . '</label><input id="' . $name . '" name="' . $name . '" type="' . $type . '"></div>';
$radio = static fn( string $value ): string => '<label><input type="radio" name="slot" value="' . $value . '"> ' . $value . '</label>';
$form  = static fn( string $one, string $two, string $done = '' ): string => '<form class="pager" action="/book" method="post"><div class="track"><div class="page">' . $one . '</div><div class="page">' . $two . '</div>' . $done . '</div><div class="nav"><button type="button">Go on</button><button type="submit">Send</button></div></form>';
$done  = '<div class="page"><h2>Booking received</h2><p>We will call you &lt;soon&gt;.</p></div>';

/** Compile a page and return its producer form entity. */
$compile = static function ( string $form ) use ( $style ): array {
	$html        = '<!doctype html><html lang="en"><head><title>Book</title><style>' . $style . '</style></head><body><main><h1>Book</h1>' . $form . '</main></body></html>';
	$plan        = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray()['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	return Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan )[0];
};
$seed = static function ( array $entity, array $registered ): array {
	$GLOBALS['ssi_jetpack_registered_form_blocks'] = $registered;
	return Static_Site_Importer_Form_Seeder::seed( Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => array( $entity ) ) ) )['forms'][0];
};
/** Every block of one type in the tree, in order. */
$find = static function ( array $blocks, string $name ) use ( &$find ): array {
	$found = array();
	foreach ( $blocks as $block ) {
		$found = array_merge( $found, $name === $block['blockName'] ? array( $block ) : array(), $find( $block['innerBlocks'], $name ) );
	}
	return $found;
};
$labels  = static fn( array $block ): array => array_map( static fn( array $label ): string => $label['attrs']['label'], $find( array( $block ), 'jetpack/label' ) );
$reasons = static fn( array $row ): array => array_column( $row['computed_layout_receipt']['losses'], 'reason_code' );

$cases = array(
	'two steps and a completion panel' => array(
		'form'   => $form( '<h2>About you</h2>' . $field( 'name' ) . $field( 'email', 'email' ), $field( 'city' ), $done ),
		'steps'  => array( array( 'Name', 'Email' ), array( 'City' ) ),
		'thanks' => array( 'Booking received', 'We will call you &lt;soon&gt;.' ),
	),
	'two steps without a completion panel' => array(
		'form'  => $form( $field( 'name' ), $field( 'city' ) ),
		'steps' => array( array( 'Name' ), array( 'City' ) ),
	),
	'one radio field across two steps' => array(
		'form' => $form( $field( 'name' ) . $radio( 'Morning' ), $field( 'city' ) . $radio( 'Evening' ), $done ),
		'loss' => true,
	),
	'a provider without step blocks' => array(
		'form'       => $form( $field( 'name' ), $field( 'city' ), $done ),
		'registered' => $flat_blocks,
		'loss'       => true,
	),
	'a form without steps' => array(
		'form'     => '<form class="plain" action="/book" method="post">' . $field( 'name' ) . '<button type="submit">Send</button></form>',
		'declared' => false,
	),
);

$checks = array();
foreach ( $cases as $label => $case ) {
	$entity = $compile( $case['form'] );
	$row    = $seed( $entity, $case['registered'] ?? array_merge( $flat_blocks, $step_blocks ) );
	$markup = (string) $row['block_markup'];
	$blocks = parse_blocks( $markup );

	$checks[ "{$label}: producer declaration" ] = ( $case['declared'] ?? true ) === isset( $entity['steps'] );
	if ( ! isset( $case['steps'] ) ) {
		// Declared or not, a form that stays flat is the form it was without the key.
		$without = $entity;
		unset( $without['steps'] );
		$flat = $seed( $without, $flat_blocks );
		$checks[ "{$label}: output is the flat form" ] = $markup === (string) $flat['block_markup'] && $row['status'] === $flat['status'] && $row['provider_layout_overlay_css'] === $flat['provider_layout_overlay_css'];
		$checks[ "{$label}: no step blocks" ]          = ! str_contains( $markup, 'jetpack/form-' ) && ! str_contains( $markup, 'multistep' );
		$checks[ "{$label}: named loss" ]              = isset( $case['loss'] ) === in_array( 'provider_form_steps_unrepresentable', $reasons( $row ), true );
		continue;
	}

	$attrs = $blocks[0]['attrs'];
	$steps = $find( $blocks, 'jetpack/form-step' );
	$track = $find( $blocks, 'jetpack/form-step-container' );
	$order = array_column( $find( $blocks, 'core/group' )[0]['innerBlocks'], 'blockName' );
	$nav   = $find( $blocks, 'jetpack/form-step-navigation' )[0]['innerBlocks'] ?? array();

	$checks[ "{$label}: maps without loss" ]            = 'mapped' === $row['status'] && array() === $reasons( $row );
	$checks[ "{$label}: provider structure" ]           = 'multistep' === ( $attrs['variationName'] ?? '' ) && array( 'jetpack/form-progress-indicator', 'jetpack/form-step-container', 'jetpack/form-step-navigation' ) === $order;
	$checks[ "{$label}: one container holds the steps" ] = 1 === count( $track ) && array( 'jetpack/form-step' ) === array_values( array_unique( array_column( $track[0]['innerBlocks'], 'blockName' ) ) );
	$checks[ "{$label}: fields per step" ]              = $case['steps'] === array_map( $labels, $steps );
	$checks[ "{$label}: track and panels represented" ] = count( $case['steps'] ) + 1 + ( isset( $case['thanks'] ) ? 1 : 0 ) === count( array_keys( array_column( $row['computed_layout_receipt']['operations'], 'strategy' ), 'provider_form_steps', true ) );
	$checks[ "{$label}: step buttons" ]                 = array( '← Back', 'Go on', 'Send' ) === array_map( static fn( array $button ): string => trim( strip_tags( $button['innerHTML'] ) ), $nav )
		&& array( true, true, true ) === array_map( static fn( array $button, string $class ): bool => in_array( $class, explode( ' ', $button['attrs']['className'] ), true ), $nav, array( 'is-previous', 'is-next', 'is-submit' ) )
		&& 1 === substr_count( $markup, 'type="submit"' );
	$checks[ "{$label}: hidden buttons stay hidden" ]   = str_contains( (string) json_encode( $row['provider_layout_overlay_css'] ), '.wp-block-jetpack-form-step-navigation .wp-block-button.is-hidden{display:none}' );
	$checks[ "{$label}: confirmation" ]                 = ( $case['thanks'] ?? array() ) === array_values( array_intersect_key( $attrs, array_flip( array( 'customThankyouHeading', 'customThankyouMessage' ) ) ) );
	$copy = implode( '', array_map( static fn( array $block ): string => serialize_block( $block ), $blocks[0]['innerBlocks'] ) );
	$checks[ "{$label}: completion is not page copy" ]  = ! str_contains( $copy, 'Booking received' ) && ! str_contains( $copy, 'We will call you' );
}

// Steps must name nodes of the form's own layout graph.
$entity = $compile( $cases['two steps and a completion panel']['form'] );
foreach ( array( 'track' => 'wrapper-99', 'completion' => 'context-99', 'schema' => 'generic/form-steps/v2' ) as $key => $value ) {
	$invalid                  = $entity;
	$invalid['steps'][ $key ] = $value;
	$result                   = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => array( $invalid ) ) );
	$checks[ "invalid {$key} is refused" ] = str_contains( (string) json_encode( $result['errors'] ?? array() ), '.steps' );
}

$failures = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
foreach ( $failures as $failure ) {
	fwrite( STDERR, "FAIL: {$failure}\n" );
}
echo count( $checks ) . ' checks, ' . count( $failures ) . " failures\n";
exit( array() === $failures ? 0 : 1 );
