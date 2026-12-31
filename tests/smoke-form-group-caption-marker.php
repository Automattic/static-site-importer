<?php
/** The gap a source caption leaves before its required star stays in the provider caption of a choice group. */
// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once dirname( __DIR__ ) . '/vendor/automattic/blocks-engine-php-transformer/php-transformer.php';

$star = '<span aria-hidden="true" class="star">*</span>';
$html = '<main><style>.caption{font-size:14px;margin:0 0 8px}.star{display:inline-block;margin-inline-start:4px}</style><form action="/visit" method="post"><label for="email">Email</label><input id="email" type="email" name="email">'
	. '<div><div id="days" class="caption">Which days suit you?' . $star . '</div><fieldset aria-labelledby="days"><label><input type="checkbox" name="d1">Monday</label><label><input type="checkbox" name="d2">Tuesday</label></fieldset></div>'
	. '<div><label id="hours" for="hours-field" class="caption">Which hours?' . $star . '</label><fieldset id="hours-field" aria-labelledby="hours"><label><input type="checkbox" name="h1">Morning</label><label><input type="checkbox" name="h2">Evening</label></fieldset></div>'
	. '<div><div id="place" class="caption">Where?</div><fieldset aria-labelledby="place"><label><input type="checkbox" name="p1">Home</label><label><input type="checkbox" name="p2">Studio</label></fieldset></div>'
	. '<button type="submit">Send</button></form></main>';
$compiled  = ( new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler() )->compile( array(
	'entrypoint' => 'index.html',
	'files'      => array( 'index.html' => $html ),
) )->toArray();
$form      = current( array_filter( $compiled['fallbacks'], static fn( array $row ): bool => ! empty( $row['controls'] ) ) );
$validated = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => array( $form ) ) );
$markup    = Static_Site_Importer_Form_Seeder::seed( $validated )['forms'][0]['block_markup'] ?? '';
preg_match_all( '/<!-- wp:jetpack\/label (\{.*?\}) \/?-->/s', $markup, $matches );
$labels = array();
foreach ( $matches[1] as $json ) {
	$label = (string) ( json_decode( $json, true )['label'] ?? '' );
	$labels[ trim( strip_tags( $label ) ) ] = $label;
}
$spaced = static fn( string $text ): bool => 1 === preg_match( '/^' . preg_quote( $text, '/' ) . '<mark style="[^"]*margin-left:4px[^"]*"[^>]*>\*<\/mark>$/', $labels[ $text . '*' ] ?? '' );
$checks = array(
	'a caption element keeps the gap before its star' => $spaced( 'Which days suit you?' ),
	'a caption label keeps the gap before its star'   => $spaced( 'Which hours?' ),
	'a caption without a star stays plain text'       => 'Where?' === ( $labels['Where?'] ?? null ),
);
foreach ( $checks as $name => $ok ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n";
}
if ( in_array( false, $checks, true ) ) {
	echo json_encode( $labels, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
	exit( 1 );
}
