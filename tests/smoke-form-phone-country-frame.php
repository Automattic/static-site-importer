<?php
/**
 * Regression for #4293: a painted frame holding a country button and a phone
 * input frames the provider's phone control alone, with the caption above it
 * and one country control, on the front end and in the editor.
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once __DIR__ . '/fixtures/form-jetpack-render.php';
require_once dirname( __DIR__ ) . '/vendor/automattic/blocks-engine-php-transformer/php-transformer.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$fixture = (string) file_get_contents( __DIR__ . '/fixtures/form-phone-country-frame.html' );
$seed    = static function ( string $html ): array {
	$compiled = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray();
	$valid    = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => array( $compiled['fallbacks'][0] ?? array() ) ) );
	$row      = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $valid['forms'] ?? array() ) )['forms'][0] ?? array();
	$blocks   = ssi_role_box_parse_blocks( (string) ( $row['block_markup'] ?? '' ) );
	$overlay  = $row['provider_layout_overlay_css'] ?? array();
	return array(
		'markup'  => (string) ( $row['block_markup'] ?? '' ),
		'front'   => isset( $blocks[0] ) ? ssi_role_box_render_form( $blocks[0] ) : '',
		'css'     => (string) ( $overlay['css'] ?? '' ),
		'editor'  => (string) ( $overlay['editor_css'] ?? '' ),
		'overlay' => $overlay,
	);
};
$source_button = static fn( array $form ): bool => str_contains( $form['markup'], 'Sélectionnez' ) || str_contains( $form['markup'], 'S\u00e9lectionnez' );
$framed        = static fn( array $form ): bool => 1 === preg_match( '/<label[^>]*>Téléphone<\/label>\s*<div class="[^"]*--box-destination-box [^"]*\bbox\b[^"]*"><div class="jetpack-field__input-phone-wrapper/', $form['front'] );
$paint         = 'background-color:rgb(250,250,240);border:1px solid rgb(51,51,51);border-radius:4px';

$form   = $seed( $fixture );
$checks = array(
	'the caption renders before the painted box, which wraps the phone control' => $framed( $form ),
	'the provider picker is the one country control' => ! $source_button( $form ) && 1 === substr_count( $form['front'], 'jetpack-combobox-trigger"' ) && str_contains( $form['markup'], '"showCountrySelector":true' ),
	'the box takes the source paint on the front end' => 1 === preg_match( '/--box-destination-box\{[^}]*' . preg_quote( $paint, '/' ) . '/', $form['css'] ),
	'the front end paints one box' => 1 === substr_count( $form['css'], 'rgb(250,250,240)' ),
	'the editor holds the caption beside the phone input, not inside it' => 1 === preg_match( '/<!-- wp:jetpack\/field-telephone [^\n]*-->\s*<div><!-- wp:jetpack\/label [^\n]*<!-- \/wp:jetpack\/label -->\s*<!-- wp:jetpack\/phone-input /', $form['markup'] ),
	'the editor paints the phone input' => 1 === preg_match( '/--shell-destination-shell\{[^}]*' . preg_quote( $paint, '/' ) . '/', $form['editor'] ),
	'no source wrapper keeps the paint around the field' => ! str_contains( $form['markup'], '"className":"box' ) && ! str_contains( $form['markup'], '"class":"box' ),
	'the overlay stays admitted' => null !== Static_Site_Importer_Form_Presentation_Overlay::validate_overlay( $form['overlay'] ),
);

$lone = $seed( str_replace( array( '<div data-field-type="CONTACTS_PHONE"><div class="field hasPrefix"><div><div class="box">', 'type="phone"></div></div></div></div>' ), array( '<div class="box">', 'type="phone"></div>' ), $fixture ) );
$checks['a frame without outer wrappers wraps the control too'] = $framed( $lone ) && ! $source_button( $lone ) && str_contains( $lone['css'], $paint );

$checks['the picker fills a box that states no height'] = 1 === preg_match( '/--prefix-destination-prefix\{[^}]*align-self:stretch!important;height:auto!important/', $form['css'] );

$sized = static fn( string $sizing ): array => $seed( str_replace( '.box{', '.box{width:100%;' . $sizing, $fixture ) );
$checks['a sized box counts its border as the source frame did'] = 1 === preg_match( '/--box-destination-box\{[^}]*width:100%;box-sizing:border-box/', $sized( 'box-sizing:border-box;' )['css'] );
$checks['a box without a source sizing rule states none'] = ! str_contains( $sized( '' )['css'], 'width:100%;box-sizing' );

$english = $seed( str_replace( "Téléphone. Sélectionnez l'indicatif du pays", 'Phone. Select a country code', $fixture ) );
$checks['an English picker name is recognised'] = $framed( $english ) && ! str_contains( $english['markup'], 'Select a country code' );

// #4349: the picker's leading icon shows until the provider paints a country's flag.
$icon    = static function ( array $form ): string {
	return preg_match( '/<button class="jetpack-combobox-trigger"[^>]*>(<span class="ssi-country-icon".*?<\/span>)<span class="jetpack-combobox-selected/s', $form['front'], $match ) ? $match[1] : '';
};
$carried = $icon( $form );
$checks['the source icon stands before the provider flag'] = str_contains( $carried, 'd="M3 12h18"' ) && 1 === substr_count( $form['front'], 'M3 12h18' );
$checks['the source arrow is not repeated'] = ! str_contains( $form['front'], 'M2 5l6 6 6-6' );
$checks['a chosen country hides the icon'] = str_contains( $carried, 'data-wp-bind--hidden="context.selectedCountry.flag"' );
$checks['the icon keeps its intrinsic size'] = str_contains( $carried, 'width:24px;height:24px' );
$checks['no icon data reaches the page classes'] = ! str_contains( $form['front'], 'ssi-country-icon-' );
$painted = $icon( $seed( str_replace( '.box input', '.prefix svg:first-child{width:max(calc(16px*1.4),20px);height:max(calc(16px*1.4),20px);color:rgb(0,90,60)}.box input', $fixture ) ) );
$checks['the icon keeps its authored size and color'] = str_contains( $painted, 'width:max(calc(16px*1.4),20px);height:max(calc(16px*1.4),20px)' ) && str_contains( $painted, 'color:rgb(0,90,60)' );
$globe   = '<svg width="24" height="24" viewBox="0 0 24 24"><path d="M3 12h18"/></svg>';
$checks['a picker with only an arrow gets no icon'] = '' === $icon( $seed( str_replace( $globe, '', $fixture ) ) );
$dialled = $seed( str_replace( $globe, $globe . '<span>+33</span>', $fixture ) );
$checks['a picker showing a dial code gets no icon'] = str_contains( $dialled['markup'], '"default":"US"' ) && '' === $icon( $dialled );

$name    = "Téléphone. Sélectionnez l'indicatif du pays";
$caption = '<div><label class="caption-text" for="phone">Téléphone</label></div>';
$kept    = array(
	'a button that does something else'    => array( str_replace( $name, 'Téléphone. Effacer le numéro', $fixture ), 'Effacer' ),
	'a country button for another field'   => array( str_replace( $name, 'Livraison. Choisissez le pays', $fixture ), 'Livraison' ),
	'a button with an incompatible popup'  => array( str_replace( '<button type="button" ', '<button type="button" aria-haspopup="unknown" ', $fixture ), 'lectionnez' ),
	'a second control'                     => array( str_replace( 'type="phone"></div>', 'type="phone"><input name="extension" type="text" aria-label="Poste"></div>', $fixture ), 'Poste' ),
	'visible copy'                         => array( str_replace( 'type="phone"></div>', 'type="phone"><p>Mobile</p></div>', $fixture ), 'Mobile' ),
	'the caption'                          => array( str_replace( array( $caption, '<span class="prefix">' ), array( '', '<label class="caption-text" for="phone">Téléphone</label><span class="prefix">' ), $fixture ), 'phone' ),
);
foreach ( $kept as $label => list( $html, $text ) ) {
	$result = $seed( $html );
	$checks[ 'a frame holding ' . $label . ' keeps its place' ] = $html !== $fixture && ! $framed( $result ) && str_contains( $result['markup'], $text ) && 1 === preg_match( '/"class(?:Name)?":"[^"]*\bbox\b/', $result['markup'] );
}

$failures = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
foreach ( $checks as $label => $ok ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
}
if ( $failures ) {
	echo "\n--- markup ---\n" . $form['markup'] . "\n--- front ---\n" . $form['front'] . "\n--- css ---\n" . $form['css'] . "\n--- editor ---\n" . $form['editor'] . "\n";
	exit( 1 );
}
echo "form phone country frame passed\n";
