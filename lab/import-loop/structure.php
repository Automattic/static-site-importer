<?php
/**
 * Block structure of an imported site, measured by WordPress itself: every
 * published page, template, template part and pattern, through parse_blocks().
 *
 * Run with `wp eval-file structure.php`: prints one JSON object. Loaded with
 * SSI_CORPUS_STRUCTURE_LIBRARY defined, it only defines the functions.
 *
 * @package StaticSiteImporter
 */

// phpcs:ignoreFile -- Operator-only corpus measurement run through wp eval-file.

/**
 * Groups, single-child groups and nesting depth of parsed blocks. A
 * single-child group is a core/group with exactly one non-null inner block;
 * depth counts named blocks, a top-level block being depth 1.
 *
 * @param array $blocks parse_blocks() output.
 * @param int   $depth  Depth of the blocks' parent.
 * @return array{groups:int,single_child_groups:int,max_depth:int,palette:array,custom:array}
 */
function ssi_corpus_block_structure( array $blocks, int $depth = 0 ): array {
	$paths = array(
		'textColor'       => array( 'color', 'text' ),
		'backgroundColor' => array( 'color', 'background' ),
		'gradient'        => array( 'color', 'gradient' ),
		'borderColor'     => array( 'border', 'color' ),
		'fontSize'        => array( 'typography', 'fontSize' ),
		'fontFamily'      => array( 'typography', 'fontFamily' ),
	);
	$zero = array_fill_keys( array_keys( $paths ), 0 );
	$out  = array( 'groups' => 0, 'single_child_groups' => 0, 'max_depth' => $depth, 'palette' => $zero, 'custom' => $zero );
	$has_value = static fn( $value ) => is_string( $value ) && '' !== trim( $value );
	foreach ( $blocks as $block ) {
		if ( empty( $block['blockName'] ) ) {
			continue;
		}
		$inner = $block['innerBlocks'] ?? array();
		if ( 'core/group' === $block['blockName'] ) {
			++$out['groups'];
			$named = array_filter( $inner, static fn( $b ) => ! empty( $b['blockName'] ) );
			if ( 1 === count( $named ) ) {
				++$out['single_child_groups'];
			}
		}
		$child = ssi_corpus_block_structure( $inner, $depth + 1 );
		$attrs = $block['attrs'] ?? array();
		$style = $attrs['style'] ?? array();
		foreach ( $paths as $key => list( $group, $property ) ) {
			$custom = $has_value( $style[ $group ][ $property ] ?? null );
			if ( 'gradient' === $key && 'core/cover' === $block['blockName'] ) {
				$custom = $custom || $has_value( $attrs['customGradient'] ?? null );
			}
			if ( 'borderColor' === $key ) {
				foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
					$custom = $custom || $has_value( $style['border'][ $side ]['color'] ?? null );
				}
			}
			$out['palette'][ $key ] += $child['palette'][ $key ] + (int) $has_value( $attrs[ $key ] ?? null );
			$out['custom'][ $key ]  += $child['custom'][ $key ] + (int) $custom;
		}
		$out['groups'] += $child['groups'];
		$out['single_child_groups'] += $child['single_child_groups'];
		$out['max_depth'] = max( $out['max_depth'], $depth + 1, $child['max_depth'] );
	}
	return $out;
}

/**
 * Sums the structure of several markup documents: groups add up, depth is the deepest.
 *
 * @param array<string,string> $documents Markup keyed by source (`page:12`, `wp_template:index`).
 */
function ssi_corpus_structure( array $documents, ?callable $parse = null ): array {
	$parse ??= 'parse_blocks';
	$total = ssi_corpus_block_structure( array() ) + array( 'documents' => count( $documents ) );
	foreach ( $documents as $markup ) {
		$one = ssi_corpus_block_structure( $parse( (string) $markup ) );
		foreach ( array( 'palette', 'custom' ) as $kind ) {
			foreach ( $one[ $kind ] as $key => $count ) {
				$total[ $kind ][ $key ] += $count;
			}
		}
		$total['groups'] += $one['groups'];
		$total['single_child_groups'] += $one['single_child_groups'];
		$total['max_depth'] = max( $total['max_depth'], $one['max_depth'] );
	}
	return $total;
}

/** Stored block documents, without rendering references or counting hooked blocks. */
function ssi_corpus_documents(): array {
	$documents = array();
	foreach ( get_posts( array( 'post_type' => array( 'page', 'wp_block' ), 'post_status' => 'publish', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC' ) ) as $post ) {
		$documents[ $post->post_type . ':' . $post->ID ] = $post->post_content;
	}
	foreach ( array( 'wp_template', 'wp_template_part' ) as $type ) {
		foreach ( get_block_templates( array(), $type ) as $template ) {
			$key = $type . ':' . $template->slug;
			if ( $template->wp_id ) {
				$documents[ $key ] = get_post_field( 'post_content', $template->wp_id, 'raw' );
			} elseif ( $file = _get_block_template_file( $type, $template->slug ) ) {
				$documents[ $key ] = file_get_contents( $file['path'] );
			}
		}
	}
	$theme = wp_get_theme();
	foreach ( array_filter( array( $theme, $theme->parent() ) ) as $source ) {
		foreach ( $source->get_block_patterns() as $file => $pattern ) {
			$documents[ 'pattern:' . $pattern['slug'] ] ??= file_get_contents( $source->get_stylesheet_directory() . '/patterns/' . $file );
		}
	}
	return $documents;
}

if ( defined( 'ABSPATH' ) && ! defined( 'SSI_CORPUS_STRUCTURE_LIBRARY' ) ) {
	echo wp_json_encode( array( 'stylesheet' => get_stylesheet() ) + ssi_corpus_structure( ssi_corpus_documents() ) ) . "\n";
}
