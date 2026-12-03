<?php
/** Load the core HTML tokenizer and its attribute helpers for standalone smokes. */
// phpcs:ignoreFile -- Standalone CLI test helper: stubs WordPress symbols outside a WordPress runtime.
require_once __DIR__ . '/core-html-api.php';

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ): string {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8', false );
	}
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ): string {
		return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8', false );
	}
}
if ( ! function_exists( 'wp_has_noncharacters' ) ) {
	function wp_has_noncharacters( string $text ): bool {
		return 1 === preg_match( '~\xEF(?:\xB7[\x90-\xAF]|\xBF[\xBE\xBF])|(?:\xF0[\x9F\xAF\xBF]|[\xF1-\xF3][\x8F\x9F\xAF\xBF]|\xF4\x8F)\xBF[\xBE\xBF]~', $text );
	}
}
if ( ! function_exists( 'wp_kses_uri_attributes' ) ) {
	function wp_kses_uri_attributes(): array {
		return array( 'action', 'href', 'src', 'formaction' );
	}
}
