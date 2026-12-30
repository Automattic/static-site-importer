<?php
/**
 * A caption whose text sits in a classed descendant keeps that descendant's classes.
 *
 * A legend can frame its text in a title element, and a label can frame its
 * text in a caption-text element while the label itself carries a small-font
 * class. The source text paints with the framing element's rules, so the
 * provider caption (the legend's copy paragraph, the field's label) must carry
 * the framing classes too. Fixture: tests/fixtures/form-caption-text-frame.html.
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI regression.
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once dirname( __DIR__ ) . '/vendor/automattic/blocks-engine-php-transformer/php-transformer.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$html      = (string) file_get_contents( __DIR__ . '/fixtures/form-caption-text-frame.html' );
$compiled  = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray();
$fallback  = array_values( array_filter( $compiled['fallbacks'], static fn( array $row ): bool => ! empty( $row['controls'] ) ) )[0];
$validated = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => array( $fallback ) ) );
$row       = Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $validated['forms'] ) )['forms'][0];
$markup    = $row['block_markup'];

$classes = static fn( array $attrs ): array => preg_split( '/\s+/', trim( (string) ( $attrs['className'] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY );
$labels  = array();
preg_match_all( '/<!-- wp:jetpack\/label (\{.*?\}) \/?-->/s', $markup, $matches );
foreach ( $matches[1] as $json ) {
	$attrs                    = json_decode( $json, true ) ?: array();
	$labels[ $attrs['label'] ] = $classes( $attrs );
}
$legend = null;
if ( preg_match( '/<!-- wp:(?:core\/)?paragraph ?(\{.*?\})? -->\s*<p[^>]*>Name<\/p>/s', $markup, $match ) ) {
	$legend = $classes( json_decode( $match[1] ?? '{}', true ) ?: array() );
}

$failures = array();
if ( 'mapped' !== $row['status'] || ! empty( $validated['errors'] ) ) {
	$failures[] = 'form did not map: ' . $row['status'];
}
if ( null === $legend || ! in_array( 'title', $legend, true ) ) {
	$failures[] = 'legend copy carries the title class that sizes its text: ' . json_encode( $legend );
}
foreach ( array( 'First Name', 'Last Name' ) as $name ) {
	$label = $labels[ $name ] ?? array();
	if ( ! in_array( 'caption-text', $label, true ) || ! in_array( 'caption', $label, true ) ) {
		$failures[] = "$name label carries its caption-text frame and keeps its own label class: " . json_encode( $label );
	}
}
// A label whose text is not framed keeps exactly its own classes.
if ( array_values( array_diff( $labels['Email'] ?? array(), array( 'title' ) ) ) !== array_values( preg_grep( '/^ssi-form__/', $labels['Email'] ?? array() ) ) || ! in_array( 'title', $labels['Email'] ?? array(), true ) ) {
	$failures[] = 'unframed Email label keeps only its own classes: ' . json_encode( $labels['Email'] ?? null );
}
// The frame's classes can size it by the source label (`height:100%`). On the
// provider label itself that would be the height of the whole field.
$css = $row['provider_layout_overlay_css'];
foreach ( array( 'First Name' => true, 'Last Name' => true, 'Email' => false ) as $name => $framed ) {
	$hook = current( preg_grep( '/^ssi-form__.*label-[0-9]+$/', $labels[ $name ] ?? array() ) );
	foreach ( array( 'css', 'editor_css' ) as $surface ) {
		$own = is_string( $hook ) && 1 === preg_match( '/\.' . preg_quote( $hook, '/' ) . '[^{}]*\{[^}]*(?<![-a-z])height:auto/', $css[ $surface ] ?? '' );
		if ( $framed !== $own ) {
			$failures[] = "$surface: $name label " . ( $framed ? 'is as tall as its text' : 'gets no height' );
		}
	}
}
if ( array() !== $failures ) {
	fwrite( STDERR, 'FAIL ' . implode( "\nFAIL ", $failures ) . "\n" . $markup . "\n" );
	exit( 1 );
}
echo "PASS form caption text frame classes\n";
