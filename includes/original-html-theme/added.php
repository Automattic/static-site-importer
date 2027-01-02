<?php
/**
 * What is added to the site after the import: pages, posts, and blocks of plugins.
 *
 * The design has no rules for these. They get its header and footer, and added.css
 * gives them its width, and its look for buttons and fields. A page that is as the
 * design made it gets none of this.
 *
 * @package ImportedDesign
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The page template for a page without a header or footer. */
const IMPORTED_DESIGN_BARE = 'no-header-footer';

/** Whether someone chose to show the page without a header or footer. */
function imported_design_is_bare( WP_Post $post ): bool {
	return IMPORTED_DESIGN_BARE === get_page_template_slug( $post );
}

/** Whether the block is a header or footer. */
function imported_design_is_edge( array $block ): bool {
	return 'core/template-part' === $block['blockName'] && in_array( $block['attrs']['area'] ?? '', array( 'header', 'footer' ), true );
}

/**
 * Remove parts at every depth. Each child has a matching null slot in innerContent.
 */
function imported_design_without_parts( array $blocks ): array {
	foreach ( $blocks as $index => &$block ) {
		if ( imported_design_is_edge( $block ) ) {
			unset( $blocks[ $index ] );
		} elseif ( $block['innerBlocks'] ) {
			$children = imported_design_without_parts( $block['innerBlocks'] );
			$child    = 0;
			foreach ( $block['innerContent'] as $slot => $text ) {
				if ( null === $text && ! isset( $children[ $child++ ] ) ) {
					unset( $block['innerContent'][ $slot ] );
				}
			}
			$block['innerBlocks'] = array_values( $children );
		}
	}
	return $blocks;
}

/** Named sections survive text edits. Native blocks without metadata can also survive unchanged. */
function imported_design_keeps_sections( array $blocks, array $frame ): bool {
	foreach ( $blocks as $block ) {
		if ( null === $block['blockName'] || 'core/template-part' === $block['blockName'] ) {
			continue;
		}
		if ( in_array( md5( serialize_block( $block ) ), $frame['sections'] ?? array(), true ) ||
			( in_array( $block['blockName'], $frame['made_of'] ?? array(), true ) &&
				( isset( $block['attrs']['metadata']['original'] ) || isset( $block['attrs']['metadata']['name'] ) ) ) ) {
			return true;
		}
		if ( imported_design_keeps_sections( $block['innerBlocks'], $frame ) ) {
			return true;
		}
	}
	return false;
}

/** Only new pages and replacements need parts supplied by the theme. */
function imported_design_with_parts( array $blocks, ?array $frame ): array {
	$has = array();
	foreach ( array( 'header', 'footer' ) as $area ) {
		$has[ $area ] = imported_design_has_part( $blocks, $area );
	}
	if ( null !== $frame && ( in_array( true, $has, true ) || imported_design_keeps_sections( $blocks, $frame ) ) ) {
		return $blocks;
	}
	foreach ( array_keys( $has, false, true ) as $area ) {
		$slug = null === $frame ? $area : ( $frame['parts'][ $area ] ?? '' );
		if ( '' === $slug || ! is_file( __DIR__ . '/parts/' . $slug . '.html' ) ) {
			continue;
		}
		$part = parse_blocks( '<!-- wp:template-part ' . wp_json_encode( compact( 'slug', 'area' ) ) . ' /-->' );
		if ( 'header' === $area ) {
			array_unshift( $blocks, $part[0] );
		} else {
			$blocks[] = $part[0];
		}
	}
	return $blocks;
}

/**
 * The kinds of block the import placed directly in a page. A page made later, or with other content than the design's, has none.
 *
 * @param array<int,array<string,mixed>> $blocks Blocks of the page as it was saved.
 * @param ?array<string,mixed>           $frame  The page's own frame.
 * @return array<int,string>
 */
function imported_design_made_of( array $blocks, ?array $frame ): array {
	return null !== $frame && imported_design_keeps_sections( $blocks, $frame ) ? $frame['made_of'] : array();
}

/** Whether a block needs the design's width. HTML, a group with a class and a block of full width have their own. */
function imported_design_needs_width( array $block, array $made_of ): bool {
	return ! in_array( $block['blockName'], array( null, 'core/html', 'core/template-part' ), true )
		&& ! in_array( $block['blockName'], $made_of, true )
		&& ! isset( $block['attrs']['metadata']['original'] )
		&& 'full' !== ( $block['attrs']['align'] ?? '' )
		&& ( 'core/group' !== $block['blockName'] || '' === ( $block['attrs']['className'] ?? '' ) );
}

/**
 * The page's own part, with the design's width round what was added to it.
 *
 * @param array<int,array<string,mixed>> $blocks  Blocks in their order.
 * @param array<int,string>              $made_of Kinds of block the import placed directly in this page.
 */
function imported_design_render_blocks( array $blocks, array $made_of ): string {
	$html  = array();
	$added = array();
	$close = static function ( array &$html, array &$added ): void {
		if ( $added ) {
			$html[] = '<div class="imported-design-added">' . implode( "\n", $added ) . '</div>';
			$added  = array();
			imported_design_uses_added( true );
		}
	};
	foreach ( $blocks as $block ) {
		if ( imported_design_needs_width( $block, $made_of ) ) {
			$added[] = render_block( $block );
		} else {
			$close( $html, $added );
			$html[] = render_block( $block );
		}
	}
	$close( $html, $added );
	return implode( "\n", $html );
}

/** Whether the page needs added.css. Only the page's blocks tell, so they are rendered before its head. */
function imported_design_uses_added( bool $found = false ): bool {
	static $is_used = false;
	$is_used        = $is_used || $found;
	return $is_used;
}

// After the design's own styles, which take the space from every element in many designs.
add_action(
	'wp_head',
	static function (): void {
		if ( defined( 'IMPORTED_DESIGN_CANVAS' ) && ! imported_design_uses_added() ) {
			return;
		}
		// Blocks in rows and columns need core's rules for them.
		echo '<style id="imported-design-added">' . wp_strip_all_tags( wp_get_global_stylesheet( array( 'base-layout-styles' ) ) . "\n" . file_get_contents( __DIR__ . '/added.css' ) ) . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Styles from core and from a file of this theme.
	},
	101
);
