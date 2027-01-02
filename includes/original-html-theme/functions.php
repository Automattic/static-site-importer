<?php
/**
 * An imported design: the site's own HTML, styles and scripts, with core blocks inside.
 *
 * The page content holds the design's HTML in core blocks. This file takes off
 * what core adds around those blocks, prints each page's own head and scripts,
 * and shows the design in the editor. It needs no plugin.
 *
 * @package ImportedDesign
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const IMPORTED_DESIGN_PAGE_META   = '_imported_design_page';
const IMPORTED_DESIGN_TEXT        = 'is-inline-text';
const IMPORTED_DESIGN_ICON        = '/<link\b(?=[^>]*\srel=["\']?[^"\'>]*\bicon\b)(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i';
const IMPORTED_DESIGN_DESCRIPTION = '/<meta\b(?=[^>]*\sname=["\']?description["\'\s\/>])(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i';

/** What a page says about itself to search engines and when it is shared. */
const IMPORTED_DESIGN_ABOUT = '~<meta\b(?=[^>]*\s(?:name|property)=["\']?(?:description|og:|twitter:))(?:[^>"\']|"[^"]*"|\'[^\']*\')*>|<script\b(?=[^>]*=["\']?application/ld\+json)[^>]*>.*?</script\s*>~is';

require_once __DIR__ . '/attributes.php';
require_once __DIR__ . '/forms.php';

/** What each page of the design needs around its blocks, by the page's file in the design. */
function imported_design_frames(): array {
	static $frames = null;
	if ( null === $frames ) {
		// A file with code, so that nobody can read a protected page's scripts at the file's address.
		$frames = json_decode( (string) include __DIR__ . '/frames.php', true );
		$frames = is_array( $frames ) ? $frames : array();
	}
	return $frames;
}

/** The frame a page was imported with, or null for one made later. */
function imported_design_own_frame( $post ): ?array {
	$key = $post instanceof WP_Post ? (string) get_post_meta( $post->ID, IMPORTED_DESIGN_PAGE_META, true ) : '';
	return '' === $key ? null : ( imported_design_frames()[ $key ] ?? null );
}

/** The page or post being shown, or null. WordPress also names the one at an address it does not show, such as a draft's. */
function imported_design_shown(): ?WP_Post {
	$post = is_singular() ? get_queried_object() : null;
	return $post instanceof WP_Post && in_array( $post->ID, wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ), true ) ? $post : null;
}

/** The page that holds the design's home page, whose frame others borrow. */
function imported_design_home(): ?WP_Post {
	static $home = false;
	if ( false === $home ) {
		$key   = (string) array_key_first( imported_design_frames() );
		$front = (int) get_option( 'page_on_front' );
		if ( ! $front || get_post_meta( $front, IMPORTED_DESIGN_PAGE_META, true ) !== $key ) {
			$found = get_posts(
				array(
					'post_type'   => 'page',
					'post_status' => 'any',
					'numberposts' => 1,
					'fields'      => 'ids',
					'meta_key'    => IMPORTED_DESIGN_PAGE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Once, and only when the owner chose another home page.
					'meta_value'  => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The same.
				)
			);
			$front = (int) ( $found[0] ?? 0 );
		}
		$home = $front ? get_post( $front ) : null;
	}
	return $home;
}

/**
 * The frame to show a page in. A page made later borrows the home page's.
 *
 * It is whole only for who may see the page it belongs to, or in the editor may
 * edit it. Everybody else gets how the page looks, and nothing it says.
 */
function imported_design_frame( $post = null ): array {
	$post  = $post ?? imported_design_shown();
	$from  = null === imported_design_own_frame( $post ) ? imported_design_home() : $post;
	$frame = ( imported_design_own_frame( $from ) ?? ( array_values( imported_design_frames() )[0] ?? array() ) ) + array(
		'html'          => array(),
		'body'          => array(),
		'main'          => null,
		'viewport'      => 'width=device-width, initial-scale=1',
		'head'          => '',
		'head_scripts'  => '',
		'foot_scripts'  => '',
		'sprite'        => '',
		'editor_styles' => array(),
		'description'   => '',
	);
	if ( $from !== $post ) {
		// The page shown is another one than these words are about.
		$frame = array_merge( $frame, preg_replace( IMPORTED_DESIGN_ABOUT, '', array_intersect_key( $frame, array_flip( array( 'head', 'head_scripts', 'foot_scripts' ) ) ) ), array( 'description' => '' ) );
	}
	if ( ! $from instanceof WP_Post ) {
		$is_seen = false;
	} elseif ( is_admin() ) {
		$is_seen = current_user_can( 'edit_post', $from->ID );
	} else {
		$is_seen = ! post_password_required( $from ) && ( imported_design_shown()?->ID === $from->ID || is_post_publicly_viewable( $from ) || current_user_can( 'read_post', $from->ID ) );
	}
	return $is_seen ? $frame : imported_design_locked_frame( $frame );
}

/** How a page looks, and nothing it says. */
function imported_design_locked_frame( array $frame ): array {
	$tag  = new Imported_Design_Tags( $frame['head'] );
	$head = '';
	while ( $tag->next_tag() ) {
		// A style element is one tag to the reader, with its rules in it.
		if ( 'STYLE' === $tag->get_tag() || ( 'LINK' === $tag->get_tag() && preg_match( '/\b(?:stylesheet|preconnect|icon)\b/i', (string) $tag->get_attribute( 'rel' ) ) ) ) {
			list( $start, $end ) = $tag->place();
			$head               .= substr( $frame['head'], $start, $end - $start ) . "\n";
		}
	}
	$looks = array_flip( array( 'class', 'style', 'lang', 'dir' ) );
	return array(
		'html'          => array_intersect_key( $frame['html'], $looks ),
		'body'          => array_intersect_key( $frame['body'], $looks ),
		'main'          => array(
			'open'  => '<main>',
			'close' => '</main>',
		),
		'viewport'      => $frame['viewport'],
		'head'          => $head,
		'head_scripts'  => '',
		'foot_scripts'  => '',
		'sprite'        => '',
		'editor_styles' => $frame['editor_styles'],
		'description'   => '',
	);
}

function imported_design_attributes( array $attributes ): string {
	$html = '';
	foreach ( $attributes as $name => $value ) {
		$html .= ' ' . $name . '="' . str_replace( array( '&', '"' ), array( '&amp;', '&quot;' ), $value ) . '"';
	}
	return $html;
}

add_action(
	'init',
	static function (): void {
		// The design's words, quotes and images stay exactly as the design wrote them.
		foreach ( array( 'wptexturize', 'convert_smilies', 'capital_P_dangit', 'wpautop', 'shortcode_unautop', 'wp_filter_content_tags', 'wp_replace_insecure_home_url' ) as $filter ) {
			$priority = has_filter( 'the_content', $filter );
			if ( false !== $priority ) {
				remove_filter( 'the_content', $filter, $priority );
			}
		}
		remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
		remove_action( 'wp_print_styles', 'print_emoji_styles' );
		remove_action( 'wp_enqueue_scripts', 'wp_enqueue_emoji_styles' );
		remove_filter( 'render_block', 'wp_render_layout_support_flag', 10 );
	}
);
add_filter( 'run_wptexturize', '__return_false' );
add_filter( 'pre_wp_get_loading_optimization_attributes', '__return_empty_array' );
add_filter( 'wp_img_tag_add_auto_sizes', '__return_false' );
add_filter( 'wp_img_tag_add_decoding_attr', '__return_false' );
add_filter( 'wp_lazy_loading_enabled', '__return_false' );
add_filter( 'should_load_separate_core_block_assets', '__return_true' );

// Layout classes only for blocks someone gave a layout in the editor.
add_filter(
	'render_block',
	static function ( $html, $block ) {
		$own = empty( $block['attrs']['layout'] ) && in_array( $block['blockName'], array( 'core/group', 'core/html' ), true );
		return $own ? $html : wp_render_layout_support_flag( $html, $block );
	},
	10,
	2
);

/** Set the attributes a core block cannot hold. An empty one is written without a value. */
function imported_design_set_attributes( WP_HTML_Tag_Processor $tag, array $attributes ): void {
	foreach ( $attributes as $name => $value ) {
		$value = imported_design_safe_attribute( strtolower( (string) $tag->get_tag() ), (string) $name, $value );
		if ( null !== $value ) {
			$tag->set_attribute( $name, '' === $value ? true : $value );
		}
	}
}

/** What a block's settings keep of the design's element, whoever wrote them. */
function imported_design_original( array $block ): array {
	$original = $block['attrs']['metadata']['original'] ?? null;
	$original = is_array( $original ) ? $original : array();
	return array( 'attrs' => is_array( $original['attrs'] ?? null ) ? $original['attrs'] : array() ) + $original;
}

/** The design's own `<img>` from a core image block: its classes and attributes, without the figure. */
function imported_design_image( string $html, array $block, array $original ): string {
	if ( ! preg_match( '~<figure\b([^>]*)>\s*(<img\b[^>]*>)\s*</figure>~', $html, $match ) ) {
		return $html;
	}
	$figure = new WP_HTML_Tag_Processor( '<figure' . $match[1] . '>' );
	$figure->next_tag();
	$image = new WP_HTML_Tag_Processor( $match[2] );
	$image->next_tag();
	foreach ( array( 'class', 'style', 'decoding' ) as $added ) {
		$image->remove_attribute( $added );
	}
	$class = trim( (string) preg_replace( '~(^|\s)(wp-block-image|size-\S+)(?=\s|$)~', ' ', (string) $figure->get_attribute( 'class' ) ) );
	if ( '' !== $class ) {
		$image->set_attribute( 'class', $class );
	}
	if ( $figure->get_attribute( 'id' ) ) {
		$image->set_attribute( 'id', $figure->get_attribute( 'id' ) );
	}
	$attributes = $original['attrs'];
	if ( $image->get_attribute( 'src' ) !== $original['src'] ) {
		// Someone chose another photo, so the sizes written for the first one do not fit it.
		$size = wp_get_attachment_metadata( (int) ( $block['attrs']['id'] ?? 0 ) );
		unset( $attributes['srcset'], $attributes['sizes'] );
		foreach ( array( 'width', 'height' ) as $side ) {
			if ( isset( $attributes[ $side ] ) && ! empty( $size[ $side ] ) ) {
				$attributes[ $side ] = (string) $size[ $side ];
			} else {
				unset( $attributes[ $side ] );
			}
		}
	}
	imported_design_set_attributes( $image, $attributes );
	return $image->get_updated_html();
}

// What core's blocks add comes off again, so the page's HTML is the design's own.
add_filter(
	'render_block',
	static function ( $html, $block ) {
		$name     = (string) $block['blockName'];
		$original = imported_design_original( $block );
		if ( 'core/html' === $name ) {
			return trim( $html );
		}
		if ( 'core/paragraph' === $name && in_array( IMPORTED_DESIGN_TEXT, explode( ' ', $block['attrs']['className'] ?? '' ), true ) ) {
			return preg_replace( '~^\s*<p\b[^>]*>(.*)</p>\s*$~s', '$1', $html );
		}
		if ( 'core/image' === $name && isset( $original['src'] ) ) {
			return imported_design_image( $html, $block, $original );
		}
		if ( ! in_array( $name, array( 'core/paragraph', 'core/heading', 'core/list', 'core/list-item', 'core/group' ), true ) ) {
			return $html;
		}
		$tag = new WP_HTML_Tag_Processor( trim( $html ) );
		if ( $tag->next_tag() ) {
			$tag->remove_class( 'wp-block-' . substr( $name, 5 ) );
			imported_design_set_attributes( $tag, $original['attrs'] );
		}
		return $tag->get_updated_html();
	},
	20,
	2
);
// Core adds this class after the filter above.
add_filter(
	'render_block_core/paragraph',
	static function ( $html ) {
		$tag = new WP_HTML_Tag_Processor( $html );
		if ( $tag->next_tag( array( 'tag_name' => 'p' ) ) ) {
			$tag->remove_class( 'wp-block-paragraph' );
		}
		return $tag->get_updated_html();
	},
	99
);

/** Go to the next tag that the theme did not put there, such as its line under a form and the fields it adds. */
function imported_design_next_tag( WP_HTML_Tag_Processor $tag ): bool {
	while ( $tag->next_tag() ) {
		if ( null === $tag->get_attribute( 'data-imported' ) ) {
			return true;
		}
		if ( 'SPAN' === $tag->get_tag() ) {
			$tag->next_tag(
				array(
					'tag_name'    => 'SPAN',
					'tag_closers' => 'visit',
				)
			);
		}
	}
	return false;
}

/**
 * Give a shared header or footer what this page has on its tags instead: the mark on its own link, or a class of its own.
 *
 * A tag is known by its name, the link it is or comes before, and its number among those with the same. What someone has
 * changed in the part since the import is left as it is, but for the classes in which this page differs. A page made later
 * has only its own link marked, where the design tells browsers which page is shown.
 */
function imported_design_part_attributes( string $html, string $slug ): string {
	$frame  = imported_design_own_frame( imported_design_shown() );
	$frames = null === $frame ? imported_design_frames() : array( $frame );
	$rows   = array();
	foreach ( $frames as $one ) {
		foreach ( $one['part_attributes'] ?? array() as $row ) {
			if ( $slug === $row['slug'] && ( null !== $frame || isset( $row['set']['aria-current'] ) ) ) {
				$rows[ strtoupper( $row['tag'] ) . '|' . $row['link'] . '|' . $row['nth'] ] = $row['set'];
			}
		}
	}
	if ( ! $rows ) {
		return $html;
	}
	$text = static fn( $value ): string => is_string( $value ) ? trim( (string) preg_replace( '/\s+/', ' ', $value ) ) : '';
	$tags = array();
	$tag  = new WP_HTML_Tag_Processor( $html );
	while ( imported_design_next_tag( $tag ) ) {
		$tags[] = array( (string) $tag->get_tag(), 'A' === $tag->get_tag() ? $tag->get_attribute( 'href' ) : null, $text( $tag->get_attribute( 'class' ) ) );
	}
	$link = '';
	$keys = array();
	for ( $at = count( $tags ) - 1; $at >= 0; --$at ) {
		$link        = is_string( $tags[ $at ][1] ) ? $tags[ $at ][1] : $link;
		$keys[ $at ] = $tags[ $at ][0] . '|' . ( 0 === $at && 'A' !== $tags[ $at ][0] ? '' : $link ) . '|';
	}
	$seen  = array();
	$marks = array();
	foreach ( array_keys( $tags ) as $at ) {
		$seen[ $keys[ $at ] ] = ( $seen[ $keys[ $at ] ] ?? -1 ) + 1;
		$keys[ $at ]         .= $seen[ $keys[ $at ] ];
		if ( null === $frame && isset( $rows[ $keys[ $at ] ] ) ) {
			$marks[ $tags[ $at ][2] ] = true;
		}
	}
	$path = static fn( string $address ): string => untrailingslashit( (string) wp_parse_url( $address, PHP_URL_PATH ) );
	// A search has the address of the home page.
	$here = is_singular() || is_home() ? $path( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ) ) : null;
	$at   = -1;
	$tag  = new WP_HTML_Tag_Processor( $html );
	while ( imported_design_next_tag( $tag ) ) {
		++$at;
		if ( null === $frame ) {
			$link = $tags[ $at ][1];
			if ( is_string( $link ) && isset( $marks[ $tags[ $at ][2] ] ) && ! str_contains( $link, '#' ) && $path( $link ) === $here ) {
				$tag->set_attribute( 'aria-current', 'page' );
			}
			continue;
		}
		foreach ( $rows[ $keys[ $at ] ] ?? array() as $name => list( $shared, $own ) ) {
			$has = $tag->get_attribute( $name );
			if ( 'class' === $name && $text( $has ) !== (string) $shared ) {
				// Someone gave the tag other classes. Those this page differs in still come and go.
				list( $before, $after ) = array( explode( ' ', (string) $shared ), explode( ' ', (string) $own ) );
				array_map( array( $tag, 'remove_class' ), array_filter( array_diff( $before, $after ) ) );
				array_map( array( $tag, 'add_class' ), array_filter( array_diff( $after, $before ) ) );
				continue;
			}
			if ( 'class' !== $name && ( true === $has ? '' : $has ) !== $shared ) {
				continue;
			}
			if ( null === $own ) {
				$tag->remove_attribute( $name );
			} else {
				$tag->set_attribute( $name, $own );
			}
		}
	}
	return $tag->get_updated_html();
}

/** The ids in a piece of a page. @return array<string,true> */
function imported_design_ids( string $html ): array {
	$ids = array();
	$tag = new WP_HTML_Tag_Processor( $html );
	while ( $tag->next_tag() ) {
		$id = $tag->get_attribute( 'id' );
		// Every page has a main part, so a link to skip to it stays as it is.
		if ( is_string( $id ) && 'MAIN' !== $tag->get_tag() ) {
			$ids[ $id ] = true;
		}
	}
	return $ids;
}

/**
 * On a page the design does not have, a link to a section of its home page goes to that page.
 *
 * What is on neither page is left alone: the design's script may use it as a button.
 */
function imported_design_section_links( string $html ): string {
	$post = imported_design_shown();
	$home = get_post( (int) get_option( 'page_on_front' ) );
	if ( null !== imported_design_own_frame( $post ) || ! $home instanceof WP_Post || null === imported_design_own_frame( $home ) || ! str_contains( $html, '#' ) ) {
		return $html;
	}
	$here = $post instanceof WP_Post ? $post->post_content : '';
	foreach ( array( 'header', 'footer' ) as $area ) {
		$here .= is_file( __DIR__ . '/parts/' . $area . '.html' ) ? file_get_contents( __DIR__ . '/parts/' . $area . '.html' ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file of this theme.
	}
	$away = array_diff_key( imported_design_ids( $home->post_content ), imported_design_ids( $here . $html ) );
	$tag  = new WP_HTML_Tag_Processor( $html );
	while ( $tag->next_tag( array( 'tag_name' => 'a' ) ) ) {
		$href = (string) $tag->get_attribute( 'href' );
		if ( str_starts_with( $href, '#' ) && isset( $away[ rawurldecode( substr( $href, 1 ) ) ] ) ) {
			$tag->set_attribute( 'href', home_url( '/' ) . $href );
		}
	}
	return $tag->get_updated_html();
}

add_filter(
	'render_block_core/template-part',
	static function ( $html, $block ) {
		if ( is_page() && 'no-header-footer' === get_page_template_slug( get_queried_object_id() ) && in_array( $block['attrs']['area'] ?? '', array( 'header', 'footer' ), true ) ) {
			return '';
		}
		// The part's own wrapper is not in the design.
		$html = trim( (string) preg_replace( '~^\s*<(\w+) class="[^"]*wp-block-template-part[^"]*">(.*)</\1>\s*$~s', '$2', $html ) );
		return imported_design_part_attributes( imported_design_section_links( $html ), (string) ( $block['attrs']['slug'] ?? '' ) );
	},
	10,
	2
);

/** Let plugins and shortcodes work on the page's own part, where they expect to: inside `<main>`, below the header. */
function imported_design_filter_content( string $html ): string {
	$priority = has_filter( 'the_content', 'do_blocks' );
	$embed    = $GLOBALS['wp_embed'] ?? null;
	$embeds   = $embed instanceof WP_Embed ? has_filter( 'the_content', array( $embed, 'autoembed' ) ) : false;
	if ( false !== $priority ) {
		remove_filter( 'the_content', 'do_blocks', $priority );
	}
	if ( false !== $embeds ) {
		remove_filter( 'the_content', array( $embed, 'autoembed' ), $embeds );
	}
	$html = (string) apply_filters( 'the_content', $html ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own hook.
	if ( false !== $priority ) {
		add_filter( 'the_content', 'do_blocks', $priority );
	}
	if ( false !== $embeds ) {
		add_filter( 'the_content', array( $embed, 'autoembed' ), $embeds );
	}
	return $html;
}

/** Whether the blocks place a header or footer, at any depth. */
function imported_design_has_part( array $blocks, string $area ): bool {
	foreach ( $blocks as $block ) {
		if ( ( 'core/template-part' === $block['blockName'] && ( $block['attrs']['area'] ?? '' ) === $area ) || imported_design_has_part( $block['innerBlocks'], $area ) ) {
			return true;
		}
	}
	return false;
}

/** The header or footer that pages share. */
function imported_design_shared_part( string $area ): string {
	return is_file( __DIR__ . '/parts/' . $area . '.html' ) ? do_blocks( '<!-- wp:template-part {"slug":"' . $area . '","area":"' . $area . '"} /-->' ) : '';
}

/**
 * A new page or a complete replacement needs the shared frame. When any original
 * block type remains, respect the editor's choice of which parts to keep.
 */
function imported_design_added_page( array $blocks, ?array $frame ): bool {
	return null === $frame || ( ! empty( $frame['block_types'] ) && ! array_intersect( $frame['block_types'], array_column( $blocks, 'blockName' ) ) );
}

/** Plain layout for new pages and for WordPress and plugin templates. */
function imported_design_added_styles(): void {
	$css = wp_get_global_stylesheet( array( 'base-layout-styles' ) ) . file_get_contents( __DIR__ . '/added.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A theme file.
	echo '<style id="imported-design-added">' . wp_strip_all_tags( $css ) . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core and theme styles.
}

add_action(
	'wp_head',
	static function (): void {
		if ( ! defined( 'IMPORTED_DESIGN_CANVAS' ) ) {
			imported_design_added_styles();
		}
	},
	101
);

/** The page: its blocks in order, with `<main>` round the sections. */
function imported_design_body( WP_Post $post ): string {
	$bare = 'no-header-footer' === get_page_template_slug( $post );
	if ( post_password_required( $post ) ) {
		if ( $bare ) {
			return '<main>' . get_the_password_form( $post ) . '</main>';
		}
		// Only what all pages share is shown before the password is given.
		return imported_design_shared_part( 'header' ) . '<main>' . get_the_password_form( $post ) . '</main>' . imported_design_shared_part( 'footer' );
	}
	$frame  = imported_design_frame( $post );
	$blocks = array_values( array_filter( parse_blocks( $post->post_content ), static fn( array $block ): bool => null !== $block['blockName'] || '' !== trim( $block['innerHTML'] ) ) );
	$added  = imported_design_added_page( $blocks, imported_design_own_frame( $post ) );
	if ( $added && ! $bare ) {
		foreach ( array( 'header', 'footer' ) as $area ) {
			if ( ! is_file( __DIR__ . '/parts/' . $area . '.html' ) || imported_design_has_part( $blocks, $area ) ) {
				continue;
			}
			$part = parse_blocks( '<!-- wp:template-part {"slug":"' . $area . '","area":"' . $area . '"} /-->' );
			if ( 'header' === $area ) {
				array_unshift( $blocks, $part[0] );
			} else {
				$blocks[] = $part[0];
			}
		}
	}
	$before = array();
	$inside = array();
	$after  = array();
	$group  = null;
	$plain  = $added;
	foreach ( $blocks as $block ) {
		if ( 'core/html' === $block['blockName'] || ! empty( $block['attrs']['className'] ) || 'full' === ( $block['attrs']['align'] ?? '' ) ) {
			$plain = false;
		}
		$part    = 'core/template-part' === $block['blockName'];
		$is_main = 'core/group' === $block['blockName'] && 'main' === ( $block['attrs']['tagName'] ?? '' );
		if ( $is_main && null === $group && ! $inside ) {
			$group = render_block( $block );
		} elseif ( null === $group && ! $part && empty( imported_design_original( $block )['outside'] ) ) {
			// What stands between two sections of the page belongs to the page.
			$inside   = array_merge( $inside, $after );
			$after    = array();
			$inside[] = render_block( $block );
		} elseif ( null === $group && ! $inside ) {
			$before[] = render_block( $block );
		} else {
			$after[] = render_block( $block );
		}
	}
	$open  = '';
	$close = '';
	if ( null !== $group && preg_match( '~^\s*(<main\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>)(.*)(</main>)\s*$~s', $group, $match ) ) {
		list( , $open, $group, $close ) = $match;
	} elseif ( null === $group ) {
		$group = implode( "\n", $inside );
		if ( is_array( $frame['main'] ) && $inside ) {
			$open  = $frame['main']['open'] . "\n";
			$close = "\n" . $frame['main']['close'];
		}
	}
	$group = imported_design_filter_content( $group );
	if ( $plain ) {
		add_action( 'wp_head', 'imported_design_added_styles', 101 );
		$group = '<div class="imported-design-added">' . $group . '</div>';
	}
	return implode( "\n", array_merge( $before, array( $frame['sprite'], $open . $group . $close ), $after ) );
}

// Pages are printed by canvas.php. Everything else uses the block templates.
add_filter(
	'template_include',
	static function ( $template ) {
		$post = imported_design_shown();
		// Another plugin may return an empty template. It stays empty.
		return '' !== (string) $template && null !== $post && ( 'page' === $post->post_type || null !== imported_design_own_frame( $post ) ) ? __DIR__ . '/canvas.php' : $template;
	},
	999
);

add_action(
	'wp_enqueue_scripts',
	static function (): void {
		foreach ( array( 'wp-block-library', 'global-styles', 'classic-theme-styles' ) as $style ) {
			wp_dequeue_style( $style );
		}
		// Colours and sizes chosen in the editor still need their names.
		wp_register_style( 'imported-design-presets', false, array(), '1' );
		wp_enqueue_style( 'imported-design-presets' );
		wp_add_inline_style( 'imported-design-presets', wp_get_global_stylesheet( array( 'variables', 'presets' ) ) );
		// Core's blocks write words for screen readers only, such as the title in a "Read more" link. Core hides them in the stylesheet left out above.
		wp_add_inline_style( 'imported-design-presets', '.screen-reader-text{border:0;clip-path:inset(50%);height:1px;margin:-1px;overflow:hidden;padding:0;position:absolute;width:1px;overflow-wrap:normal;word-break:normal}' );
	},
	999
);
// WordPress's toolbar, for people who are signed in, does not cover the page's own header.
add_action(
	'wp_enqueue_scripts',
	static function (): void {
		if ( is_admin_bar_showing() ) {
			wp_enqueue_script( 'imported-design-toolbar', get_theme_file_uri( 'toolbar.js' ), array(), (string) filemtime( __DIR__ . '/toolbar.js' ), true );
		}
	}
);
remove_action( 'wp_enqueue_scripts', 'wp_enqueue_global_styles' );
remove_action( 'wp_footer', 'wp_enqueue_global_styles', 1 );

/** Whether the page shown waits for its password. */
function imported_design_is_locked(): bool {
	$post = imported_design_shown();
	return null !== $post && post_password_required( $post );
}

/** The description of the page shown: the one stored with it, which may be changed in WordPress, or else the design's. */
function imported_design_description(): string {
	$post  = imported_design_shown();
	$frame = imported_design_own_frame( $post );
	if ( null === $frame || imported_design_is_locked() ) {
		return '';
	}
	$front = is_front_page() ? trim( (string) get_option( 'advanced_seo_front_page_description', '' ) ) : '';
	$own   = trim( (string) get_post_meta( $post->ID, 'advanced_seo_description', true ) );
	return '' !== $front ? $front : ( '' !== $own ? $own : ( $frame['description'] ?? '' ) );
}

/** Whether the owner chose another icon for the site than the design's. */
function imported_design_has_other_icon(): bool {
	$icon = (int) get_option( 'site_icon', 0 );
	return $icon && '' === (string) get_post_meta( $icon, '_imported_design_icon', true ) && 'attachment' === get_post_type( $icon );
}

/** The design's part of the head, with one description and one icon in the whole head. */
function imported_design_head( array $frame, string $printed ): string {
	$head        = $frame['head'];
	$description = imported_design_description();
	if ( preg_match( IMPORTED_DESIGN_DESCRIPTION, $printed ) ) {
		// An SEO plugin prints the one it was given.
		$head = (string) preg_replace( IMPORTED_DESIGN_DESCRIPTION, '', $head );
	} elseif ( '' !== $description && ( $frame['description'] ?? '' ) !== $description ) {
		$tag  = '<meta name="description" content="' . esc_attr( $description ) . '">';
		$head = preg_match( IMPORTED_DESIGN_DESCRIPTION, $head ) ? (string) preg_replace_callback( IMPORTED_DESIGN_DESCRIPTION, static fn(): string => $tag, $head, 1 ) : $tag . "\n" . $head;
	}
	return imported_design_has_other_icon() ? (string) preg_replace( IMPORTED_DESIGN_ICON, '', $head ) : $head;
}

// The design's icon is in its own part of the head. WordPress prints one only when the owner chose another.
add_filter(
	'site_icon_meta_tags',
	static fn( $tags ) => ! imported_design_has_other_icon() && preg_match( IMPORTED_DESIGN_ICON, imported_design_frame()['head'] ) ? array() : $tags,
	99
);
// Jetpack writes a description from the page's text. The page has its own.
add_filter(
	'jetpack_seo_meta_tags',
	static function ( $tags ) {
		if ( is_array( $tags ) && ( '' !== imported_design_description() || imported_design_is_locked() ) ) {
			unset( $tags['description'] );
		}
		return $tags;
	},
	99
);
add_filter(
	'jetpack_open_graph_tags',
	static function ( $tags ) {
		if ( is_array( $tags ) && imported_design_is_locked() ) {
			unset( $tags['og:description'], $tags['twitter:description'] );
			return $tags;
		}
		$description = imported_design_description();
		if ( ! is_array( $tags ) || ( '' === $description && null === imported_design_own_frame( imported_design_shown() ) ) ) {
			return $tags;
		}
		if ( '' !== $description ) {
			$tags['og:description'] = $description;
		}
		// What the design says about itself when it is shared is said once.
		$head = imported_design_frame()['head'];
		return array_filter( $tags, static fn( $name ): bool => ! preg_match( '/\s(?:property|name)=["\']?' . preg_quote( (string) $name, '/' ) . '["\'\s>]/i', $head ), ARRAY_FILTER_USE_KEY );
	},
	99
);

/** Whether a page or article of the design is shown, also when it was edited since. */
function imported_design_is_drawn(): bool {
	return null !== imported_design_own_frame( imported_design_shown() );
}
// Jetpack adds buttons and links below posts and pages. What the design drew ends where the design ends it.
foreach ( array( 'sharing_show', 'wpl_is_likes_visible', 'jetpack_relatedposts_filter_enabled_for_request' ) as $imported_design_extra ) {
	add_filter( $imported_design_extra, static fn( $show ) => imported_design_is_drawn() ? false : $show, 99 );
}
unset( $imported_design_extra );

/** What others print in the head is read first, so that nothing is said twice. Gives the level of the buffer it is read in. */
function imported_design_buffer( bool $open = false ): int {
	static $level = 0;
	if ( $open && ob_start() ) {
		$level = ob_get_level();
	}
	return $level;
}
add_action( 'wp_head', static fn() => imported_design_buffer( true ), -99 );
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- The design's own head and scripts, from this theme's files.
add_action(
	'wp_head',
	static function (): void {
		$frame   = imported_design_frame();
		$printed = imported_design_buffer() === ob_get_level() ? (string) ob_get_clean() : '';
		echo $printed, imported_design_head( $frame, $printed );
		$custom = wp_get_global_stylesheet( array( 'custom-css' ) );
		if ( $custom ) {
			echo '<style id="imported-design-custom">' . wp_strip_all_tags( $custom ) . '</style>';
		}
		echo $frame['head_scripts'];
	},
	100
);
add_action(
	'wp_footer',
	static function (): void {
		echo imported_design_frame()['foot_scripts'];
	},
	100
);
// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped

// The design's own page title, until someone renames the page.
add_filter(
	'document_title_parts',
	static function ( $parts ) {
		$post  = imported_design_shown();
		$frame = ! imported_design_is_locked() ? imported_design_own_frame( $post ) : null;
		return null !== $frame && '' !== $frame['title'] && $post->post_title === $frame['imported_title'] ? array( 'title' => $frame['title'] ) : $parts;
	}
);

/** The frame of the page open in the editor. */
function imported_design_edited_frame(): array {
	$id = (int) ( $_GET['post'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which styles to show.
	return imported_design_frame( $id ? get_post( $id ) : false );
}

add_filter(
	'block_editor_settings_all',
	static function ( $settings ) {
		$settings['disableContentOnlyForTemplateParts'] = true;
		$settings['defaultRenderingMode']               = 'post-only';
		$links = '';
		foreach ( array_merge( imported_design_edited_frame()['editor_styles'], array( get_theme_file_uri( 'editor.css' ) ) ) as $address ) {
			$external = str_starts_with( $address, 'http' ) && ! str_starts_with( $address, home_url() );
			$links   .= '<link rel="stylesheet" href="' . esc_url( $external ? $address : add_query_arg( 'v', filemtime( __DIR__ . '/frames.php' ), $address ) ) . '">' . "\n"; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- The editor's canvas takes its styles as markup.
		}
		$settings['__unstableResolvedAssets']['styles'] = ( $settings['__unstableResolvedAssets']['styles'] ?? '' ) . $links;
		return $settings;
	},
	99
);
add_action(
	'enqueue_block_editor_assets',
	static function (): void {
		$frame = imported_design_edited_frame();
		wp_enqueue_script( 'imported-design-editor', get_theme_file_uri( 'editor.js' ), array( 'wp-data', 'wp-dom-ready', 'wp-block-editor', 'wp-rich-text' ), (string) filemtime( __DIR__ . '/editor.js' ), true );
		wp_add_inline_script(
			'imported-design-editor',
			'window.importedDesign=' . wp_json_encode(
				array(
					'html'   => (object) $frame['html'],
					'body'   => (object) $frame['body'],
					'sprite' => $frame['sprite'],
				),
				JSON_HEX_TAG
			),
			'before'
		);
	}
);
