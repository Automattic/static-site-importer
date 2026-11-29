<?php
/** Canonical visual-repair stylesheet smoke coverage. */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( string $key ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) ?? ''; }
}
if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( string $title ): string { return trim( strtolower( preg_replace( '/[^a-z0-9]+/', '-', $title ) ), '-' ); }
}
if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( string $value ): string { return rtrim( $value, '/\\' ) . '/'; }
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( string $url ): string { return $url; }
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-form-presentation-overlay.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-stylesheet-materializer.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-theme-generator.php';

$assertions = 0;
$assert = static function ( bool $condition, string $message ) use ( &$assertions ): void {
	++$assertions;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};
$styles = array(
	'frontend' => array( '.compiled-site-repair { display: block; }', '.hero-shell { gap: 0; }' ),
	'editor'   => array( '.compiled-site-repair { display: block; }', '.editor-styles-wrapper .glow-orb { opacity: 1; }' ),
);
$css = "/* Static Site Importer provider layout overlay: abcdef123456 */\n.ssi-form-123456789abc > form.jetpack-contact-form__form{display:flex}\n";
$overlay = array( 'schema' => Static_Site_Importer_Form_Presentation_Overlay::OVERLAY_SCHEMA, 'css' => $css, 'sha256' => hash( 'sha256', $css ), 'bytes' => strlen( $css ) );
$writes = Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes( '/tmp/visual-repair-smoke', 'Visual Repair Smoke', '.hero{display:grid}', array(), $styles, array( $overlay, $overlay ) );
$style = (string) ( $writes['/tmp/visual-repair-smoke/style.css'] ?? '' );
$editor = (string) ( $writes['/tmp/visual-repair-smoke/assets/css/editor-style.css'] ?? '' );
$assert( str_contains( $editor, '.static-site-importer-empty-visual-group.wp-block-group__placeholder>.components-placeholder{display:none!important}' ), 'provider empty runtime wrappers receive scoped editor-only placeholder suppression' );
$assert( str_contains( $editor, ':root .is-root-container:where(.wp-site-blocks) > *{margin-block-start:0}' ) && ! str_contains( $style, '.is-root-container' ), 'Editor canvas root restates the frontend zero root block gap; the frontend stylesheet stays untouched.' );
$assert( str_contains( $style, '.hero-shell { gap: 0; }' ) && str_contains( $style, '.compiled-site-repair { display: block; }' ), 'Frontend visual repair CSS is materialized.' );
$assert( ! str_contains( $style, '.glow-orb' ), 'Editor repair CSS is excluded from the frontend stylesheet.' );
$assert( str_contains( $editor, '.glow-orb { opacity: 1; }' ) && str_contains( $editor, '.compiled-site-repair { display: block; }' ), 'Editor visual repair CSS is materialized.' );
$form  = (string) ( $writes['/tmp/visual-repair-smoke/' . Static_Site_Importer_Stylesheet_Materializer::form_stylesheet_target( 'ssi-form-123456789abc' ) ] ?? '' );
$assert( 1 === substr_count( $form, 'provider layout overlay: abcdef123456' ) && 1 === substr_count( $editor, 'provider layout overlay: abcdef123456' ), 'Provider layout overlays are content-deduplicated in the form stylesheet and the editor stylesheet.' );
$assert( ! str_contains( $style, 'ssi-form-123456789abc' ), 'A form overlay stays out of the shared frontend stylesheet every route loads.' );
$forged = $overlay;
$forged['css'] = "/* Static Site Importer provider layout overlay: abcdef123456 */\nbody{background:url(https://example.test/x)}\n";
$forged_writes = Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes( '/tmp/visual-repair-smoke', 'Visual Repair Smoke', '.hero{}', array(), array(), array( $forged ) );
$assert( ! str_contains( implode( '', $forged_writes ), 'example.test' ), 'Forged provider overlay CSS is rejected at stylesheet admission.' );
$asset_writes = Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes(
	'/tmp/visual-repair-smoke',
	'Visual Repair Smoke',
	'.hero{background:url("images/hero,wide.png")} .data{background:url(data:image/png;base64,AA==)}',
	array( 'images/hero,wide.png' => array( 'final_url' => 'https://example.test/hero.png' ) ),
	array()
);
$assert( str_contains( $asset_writes['/tmp/visual-repair-smoke/style.css'], 'url("https://example.test/hero.png")' ) && str_contains( $asset_writes['/tmp/visual-repair-smoke/style.css'], 'url(data:image/png;base64,AA==)' ), 'stylesheet URL rewriter preserves data URLs and rewrites comma-bearing asset paths.' );

echo 'PASS smoke-visual-repair-css.php (' . $assertions . " assertions)\n";
