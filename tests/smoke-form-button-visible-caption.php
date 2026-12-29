<?php
/**
 * A source button named apart from what it paints
 * (`<button aria-label="Request email updates">↗</button>`) renders its
 * visible caption and keeps the name for assistive technology. Blocks Engine
 * reports `visible_text` and `accessible_name` for such buttons (`text` stays
 * the accessible name); metadata without them falls back to `text`.
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Standalone CLI regression, using filesystem and output without WordPress.
require_once __DIR__ . '/fixtures/core-html-api.php';
$ssi_wp_root = require __DIR__ . '/fixtures/wordpress-core-root.php';
require_once $ssi_wp_root . '/wp-includes/compat-utf8.php';
require_once $ssi_wp_root . '/wp-includes/utf8.php';
if ( ! function_exists( 'wp_kses_uri_attributes' ) ) {
	function wp_kses_uri_attributes() { return array( 'action', 'href', 'src' ); }
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
}
require_once __DIR__ . '/fixtures/form-seeder-cli-stubs.php';
require_once dirname( __DIR__ ) . '/includes/integrations/jetpack/class-static-site-importer-provider-form-runtime.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = array();
$check    = static function ( bool $ok, string $name, string $detail = '' ) use ( &$failures ): void {
	if ( ! $ok ) {
		$failures[] = 'FAIL: ' . $name . ( '' !== $detail ? ' - ' . $detail : '' );
	}
};

/**
 * Seed one compiled form, with each button control's metadata adjusted by $adjust.
 *
 * @return array<string,mixed>
 */
$seed = static function ( string $form, callable $adjust ): array {
	$html        = '<!doctype html><html><head></head><body><main>' . $form . '</main></body></html>';
	$plan        = ( new ArtifactCompiler() )->compile( array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ) )->toArray()['source_reports']['wordpress_site_plan'];
	$declaration = current( array_filter( $plan['runtime_declarations'], static fn( array $row ): bool => 'forms' === ( $row['type'] ?? null ) ) );
	$validated   = Static_Site_Importer_Form_Manifest_Validator::validate_forms_manifest( array( 'forms' => Static_Site_Importer_Entity_Materializer_Registry::with_form_source_html( $declaration['payload']['entities'], $plan ) ) );
	foreach ( $validated['forms'][0]['controls'] as $index => $control ) {
		if ( 'button' === ( $control['tag'] ?? '' ) ) {
			$validated['forms'][0]['controls'][ $index ] = $adjust( $control );
		}
	}
	return Static_Site_Importer_Form_Seeder::seed( array( 'forms' => $validated['forms'] ) )['forms'][0];
};

$named_apart = static fn( array $control ): array => array_merge( $control, array( 'text' => 'Request email updates', 'visible_text' => '↗', 'accessible_name' => 'Request email updates' ) );
$caption_is_name = static function ( array $control ): array {
	unset( $control['visible_text'], $control['accessible_name'] );
	return array_merge( $control, array( 'text' => 'Send' ) );
};

// A submit (the default button type) named apart from its glyph.
$submit = $seed( '<form><label for="e">Email</label><input id="e" name="email" type="email"><button aria-label="Request email updates">↗</button></form>', $named_apart );
$markup = $submit['block_markup'];
$check( 'mapped' === $submit['status'], 'named submit maps' );
$check( (bool) preg_match( '#<button type="submit" class="wp-block-button__link wp-element-button">↗</button>#u', $markup ), 'submit renders its visible caption', $markup );
$check( ! str_contains( $markup, '>Request email updates<' ), 'submit does not paint its accessible name' );
$check( str_contains( $markup, '"staticSiteImporterAccessibleName":"Request email updates"' ), 'submit records its accessible name' );

// The runtime applies the recorded name to the rendered control.
$block    = array( 'attrs' => array( 'metadata' => array( Static_Site_Importer_Provider_Form_Runtime_V1::ACCESSIBLE_NAME_METADATA => 'Request email updates' ) ) );
$rendered = Static_Site_Importer_Provider_Form_Runtime_V1::project_button_accessible_name( '<div class="wp-block-button"><button type="submit" class="wp-block-button__link">↗</button></div>', $block );
$check( '<div class="wp-block-button"><button aria-label="Request email updates" type="submit" class="wp-block-button__link">↗</button></div>' === $rendered, 'runtime applies the accessible name', $rendered );
// The name is added as a parsed attribute: a `>` or `aria-label=` inside another
// attribute's value neither ends the tag early nor counts as the attribute.
$named   = array( 'attrs' => array( 'metadata' => array( Static_Site_Importer_Provider_Form_Runtime_V1::ACCESSIBLE_NAME_METADATA => 'onmouseover=alert(1) x' ) ) );
$split   = Static_Site_Importer_Provider_Form_Runtime_V1::project_button_accessible_name( '<a title="x>y aria-label=z" href="/next">↗</a>', $named );
$parsed  = new WP_HTML_Tag_Processor( $split );
$parsed->next_tag();
$names   = $parsed->get_attribute_names_with_prefix( '' ) ?? array();
sort( $names );
$check( array( 'aria-label', 'href', 'title' ) === $names && 'onmouseover=alert(1) x' === $parsed->get_attribute( 'aria-label' ) && 'x>y aria-label=z' === $parsed->get_attribute( 'title' ), 'runtime adds the name as one parsed attribute', $split );
$check( '<button aria-label="Kept">↗</button>' === Static_Site_Importer_Provider_Form_Runtime_V1::project_button_accessible_name( '<button aria-label="Kept">↗</button>', $block ), 'runtime keeps an existing aria-label' );
$check( '<button>Send</button>' === Static_Site_Importer_Provider_Form_Runtime_V1::project_button_accessible_name( '<button>Send</button>', array( 'attrs' => array() ) ), 'runtime leaves unnamed buttons alone' );

// A plain (non-submit) button named apart from its glyph.
$plain  = $seed( '<form><label for="n">Name</label><input id="n" name="name" type="text"><label for="m">Email</label><input id="m" name="email" type="email"><button type="button" class="next" aria-label="Next slide">→</button><button type="submit">Go</button></form>', static fn( array $control ): array => 'button' === ( $control['type'] ?? '' ) ? array_merge( $control, array( 'text' => 'Next slide', 'visible_text' => '→', 'accessible_name' => 'Next slide' ) ) : $control );
$check( (bool) preg_match( '#<button type="button" class="wp-block-button__link wp-element-button">→</button>#u', $plain['block_markup'] ), 'plain button renders its visible caption', $plain['block_markup'] );
$check( str_contains( $plain['block_markup'], '"staticSiteImporterAccessibleName":"Next slide"' ), 'plain button records its accessible name' );

// An icon-only submit paints no text (#8817 in Blocks Engine): an empty
// `visible_text` is its caption, so the button paints its icon alone and
// keeps its name for assistive technology instead of painting it: the name is
// saved as read-but-unpainted text, since core/button saves rich text with no
// characters as an empty element.
$icon_only = static fn( array $control ): array => array_merge( $control, array( 'text' => 'Join newsletter', 'visible_text' => '', 'accessible_name' => 'Join newsletter' ) );
$icon      = $seed( '<form><label for="ne">Email address</label><input id="ne" name="email" type="email" required><button type="submit" aria-label="Join newsletter"><svg width="24" height="24" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14"></path></svg></button></form>', $icon_only );
$check( 'mapped' === $icon['status'], 'icon-only submit maps' );
$check( ! str_contains( $icon['block_markup'], 'Join newsletter</button>' ) && ! str_contains( $icon['block_markup'], '>Submit</button>' ), 'icon-only submit paints neither its name nor a default caption', $icon['block_markup'] );
$check( (bool) preg_match( '#<button type="submit" class="wp-block-button__link wp-element-button"><svg\b[^>]*>.*?</svg><span class="screen-reader-text" style="position:absolute;[^"]*clip:rect\(0,0,0,0\)[^"]*">Join newsletter</span></button>#su', $icon['block_markup'] ), 'icon-only submit renders its icon with its name read but unpainted', $icon['block_markup'] );
$check( str_contains( $icon['block_markup'], '"staticSiteImporterAccessibleName":"Join newsletter"' ), 'icon-only submit records its accessible name', $icon['block_markup'] );

$icon_plain = $seed( '<form><label for="n2">Name</label><input id="n2" name="name" type="text"><label for="m2">Email</label><input id="m2" name="email" type="email"><button type="button" class="next" aria-label="Next slide"><svg width="24" height="24" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 18 6-6-6-6"></path></svg></button><button type="submit">Go</button></form>', static fn( array $control ): array => 'button' === ( $control['type'] ?? '' ) ? array_merge( $control, array( 'text' => 'Next slide', 'visible_text' => '', 'accessible_name' => 'Next slide' ) ) : $control );
$check( ! str_contains( $icon_plain['block_markup'], 'Next slide</button>' ) && ! str_contains( $icon_plain['block_markup'], '>Button</button>' ), 'icon-only plain button paints neither its name nor a default caption', $icon_plain['block_markup'] );
$check( str_contains( $icon_plain['block_markup'], '"staticSiteImporterAccessibleName":"Next slide"' ), 'icon-only plain button records its accessible name', $icon_plain['block_markup'] );
$check( (bool) preg_match( '#<svg\b[^>]*>.*?</svg><span class="screen-reader-text" style="[^"]*">Next slide</span></button>#su', $icon_plain['block_markup'] ), 'icon-only plain button renders its icon with its name read but unpainted', $icon_plain['block_markup'] );

// A button whose caption is a picture shows that picture, named like the
// button; `image` is the producer's markup for it. An unsafe one is refused,
// and the button's name stands in.
$pictured  = static fn( string $image ): callable => static fn( array $control ): array => 'Send' === ( $control['text'] ?? '' ) ? array_merge( $caption_is_name( $control ), array( 'image' => $image ) ) : $control;
$picture   = '<img src="{{wordpress-site-plan:asset:asset-1144cdbabdd33c27}}" alt="Send">';
$form      = static fn( string $type ): string => '<form><label for="p">Email</label><input id="p" name="email" type="email"><button type="' . $type . '" title="Send"><img src="send.png" alt="Send"></button>' . ( 'button' === $type ? '<button type="submit">Go</button>' : '' ) . '</form>';
$image     = $seed( $form( 'submit' ), $pictured( $picture ) );
$image_btn = $seed( $form( 'button' ), $pictured( $picture ) );
foreach ( array( 'submit' => $image, 'button' => $image_btn ) as $type => $pictured_form ) {
	$check( str_contains( $pictured_form['block_markup'], '<button type="' . $type . '" class="wp-block-button__link wp-element-button">' . $picture . '</button>' ), "image {$type} shows its picture", $pictured_form['block_markup'] );
}
foreach ( array( '<img src="javascript:alert(1)" alt="Send">', '<img src="send.png" alt="Send" onerror="alert(1)">' ) as $unsafe ) {
	$refused = $seed( $form( 'submit' ), $pictured( $unsafe ) );
	$check( str_contains( $refused['block_markup'], 'wp-element-button">Send</button>' ), 'an unsafe picture gives way to the button name', $refused['block_markup'] );
}

// Core's button saves rich text with no characters as an empty element, so an
// icon-only button with no text fails editor validation. The JS harness
// (tests/gutenberg-block-validation.test.mjs) validates this markup with
// wp.blocks.validateBlock.
if ( in_array( '--emit-icon-only-markup', $argv ?? array(), true ) ) {
	echo $icon['block_markup'] . "\n" . $icon_plain['block_markup'] . "\n" . $image['block_markup'] . "\n";
	exit( 0 );
}

// Metadata without the new fields falls back to the control text.
$fallback = $seed( '<form><label for="m">Email</label><input id="m" name="email" type="email"><button type="submit">Send</button></form>', $caption_is_name );
$check( (bool) preg_match( '#<button type="submit" class="wp-block-button__link wp-element-button">Send</button>#', $fallback['block_markup'] ), 'caption falls back to the control text', $fallback['block_markup'] );
$check( ! str_contains( $fallback['block_markup'], 'staticSiteImporterAccessibleName' ), 'no accessible name is recorded when the caption is the name' );

foreach ( $failures as $failure ) {
	fwrite( STDERR, $failure . "\n" );
}
echo empty( $failures ) ? "smoke-form-button-visible-caption: passed\n" : '';
exit( empty( $failures ) ? 0 : 1 );
