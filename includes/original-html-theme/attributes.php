<?php
/**
 * Which attributes of a design's element may be kept in a block's settings.
 *
 * Whoever writes a post writes its blocks' settings, and WordPress does not
 * filter those as it does the post's HTML. So the theme prints from them only
 * what it allows in a post's HTML, and what designs need and can do no harm. An
 * element with anything else is imported as HTML, where WordPress' own rules apply.
 *
 * @package ImportedDesign
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The attribute's value as it may be printed, or null when it may not.
 *
 * @param mixed $value Value from a block's settings.
 */
function imported_design_safe_attribute( string $tag, string $name, $value ): ?string {
	if ( ! is_string( $value ) ) {
		return null;
	}
	if ( preg_match( '/^(?:(?:data|aria)-[a-z0-9_.-]+|srcset|sizes|loading|decoding|fetchpriority|tabindex)$/', $name ) ) {
		return $value;
	}
	if ( 'style' === $name ) {
		$kept = array();
		foreach ( explode( ';', $value ) as $rule ) {
			// WordPress does not know every property. Without an address in it, a rule only changes how the element looks.
			if ( '' !== trim( $rule ) && ( preg_match( '~^\s*-{0,2}[\w-]+\s*:(?!.*(?:url|expression)\s*\()[\w\s.,%#()+*/!-]+$~is', $rule ) || '' !== safecss_filter_attr( $rule ) ) ) {
				$kept[] = $rule;
			}
		}
		return $kept ? implode( ';', $kept ) : null;
	}
	$allowed = wp_kses_allowed_html( 'post' )[ $tag ] ?? array();
	if ( empty( $allowed[ $name ] ) ) {
		return null;
	}
	$made = new WP_HTML_Tag_Processor( wp_kses( '<' . $tag . ' ' . $name . '="' . esc_attr( $value ) . '">', array( $tag => array( $name => $allowed[ $name ] ) ) ) );
	$kept = $made->next_tag() ? $made->get_attribute( $name ) : null;
	return true === $kept ? '' : $kept;
}
