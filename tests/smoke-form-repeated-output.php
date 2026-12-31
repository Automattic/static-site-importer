<?php
/**
 * A form's page states its choices and field styles once.
 *
 * A select whose option values are its labels renders them from the provider's
 * own attributes, without a second, encoded copy. Equal rules of several fields
 * share one declaration block, and a selector list names the form scope once.
 */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/core-html-api.php';
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once __DIR__ . '/fixtures/form-jetpack-render.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-stylesheet-materializer.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$seed = static function ( string $fields, string $css = '' ): array {
	$html        = '<!doctype html><html><head><title>Order</title><style>' . $css . '</style></head><body><form id="order" action="/order" method="post"><label for="email">Email</label><input id="email" name="email" type="email" required><label for="message">Message</label><textarea id="message" name="message"></textarea>' . $fields . '<button type="submit">Send</button></form></body></html>';
	$plan        = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray()['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$validated   = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan ) ) );
	return Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $validated['forms'] ) )['forms'][0];
};
// The value and selected state of every option a visitor gets, after the provider's own prompt.
$rendered = static function ( array $row ): array {
	$page = ssi_role_box_render_form( ssi_role_box_parse_blocks( $row['block_markup'] )[0] );
	$tags = new WP_HTML_Tag_Processor( $page );
	$out  = array();
	while ( $tags->next_tag( 'OPTION' ) ) {
		$out[] = array( (string) $tags->get_attribute( 'value' ), null !== $tags->get_attribute( 'selected' ) );
	}
	return array_slice( $out, 1 );
};

// Label => value lists with the option a visitor finds selected, and whether they need a separate copy.
$lists = array(
	'values equal labels'        => array( array( 'Rye' => 'Rye', 'Salt & seeds' => 'Salt & seeds' ), 0, false ),
	'with a later default'       => array( array( 'Rye' => 'Rye', 'Oat – large' => 'Oat – large' ), 1, false ),
	'own values'                 => array( array( 'Rye' => 'r', 'Oat' => 'Oat' ), 0, true ),
	'default with an ampersand'  => array( array( 'Rye' => 'Rye', 'Salt & seeds' => 'Salt & seeds' ), 1, true ),
	'label with a comma'         => array( array( 'Rye' => 'Rye', 'Oat, sliced' => 'Oat, sliced' ), 0, true ),
	'label naming an entity'     => array( array( 'Rye' => 'Rye', 'The &amp; sign' => 'The &amp; sign' ), 0, true ),
);
$checks = array();
foreach ( $lists as $name => list( $values, $selected, $copied ) ) {
	$options  = '';
	$expected = array();
	foreach ( $values as $label => $value ) {
		$chosen     = $selected === count( $expected );
		$expected[] = array( $value, $chosen );
		$options   .= '<option value="' . htmlspecialchars( $value ) . '"' . ( $chosen ? ' selected' : '' ) . '>' . htmlspecialchars( $label ) . '</option>';
	}
	$row = $seed( '<label for="loaf">Loaf</label><select id="loaf" name="loaf">' . $options . '</select>' );

	$checks[ $name . ( $copied ? ' keeps a copy' : ' keeps no copy' ) ] = 'mapped' === $row['status'] && $copied === str_contains( $row['block_markup'], 'ssi-choice-' );
	$checks[ $name . ' renders the source choices' ] = $expected === $rendered( $row );
}

$fields = '';
foreach ( array( 'loaf', 'size', 'day' ) as $name ) {
	$fields .= '<label for="' . $name . '">' . $name . '</label><select id="' . $name . '" name="' . $name . '"><option>One</option><option>Two</option></select>';
}
$row     = $seed( $fields, 'label{font-weight:700}select{appearance:none;background:linear-gradient(45deg,transparent 50%,#456 50%) right 16px center/5px 5px no-repeat,#fff;border:1px solid #abc;border-radius:9px;padding:10px 12px}' );
$overlay = $row['provider_layout_overlay_css'];
$sheets  = array_filter( Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes( '/tmp/order', 'Order', '', array(), array(), array( $overlay ) ), static fn( string $path ): bool => str_contains( $path, '/form-overlays-' ), ARRAY_FILTER_USE_KEY );
$sheet   = (string) reset( $sheets );
// Written out again, the delivered selectors are the validated ones, in order.
$expanded = preg_replace_callback( '/^([^{}:]*):is\(([^)]*)\)([^{]*)(?=\{)/m', static fn( array $rule ): string => implode( ', ', array_map( static fn( string $class ): string => $rule[1] . $class . $rule[3], explode( ', ', $rule[2] ) ) ), $sheet );

$checks['the overlay validates']               = null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $overlay );
$checks['equal fields share their select box']  = 1 === substr_count( $sheet, 'appearance:none' );
$checks['equal fields share the arrow reset']   = 1 === substr_count( $sheet, '.jetpack-field-dropdown__icon' );
$checks['a list names its scope once']          = 1 === preg_match( '/^(\.ssi-form-order--[0-9]+)\1 :is\([^)]+, [^)]+, [^)]+\) select\{/m', $sheet );
$checks['the delivered selectors are the same'] = trim( $overlay['css'] ) === trim( $expanded );

$failures = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
foreach ( $failures as $failure ) {
	fwrite( STDERR, 'FAIL: ' . $failure . "\n" );
}
echo count( $checks ) . ' checks, ' . count( $failures ) . " failures\n";
exit( $failures ? 1 : 0 );
