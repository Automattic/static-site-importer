<?php
/**
 * Theme properties the import loop used to measure in the browser, now
 * measured once by the block theme scorecard: template coverage per source
 * page type, saved navigation menus, literal block style values and page-owned
 * shell landmarks. Each case runs through the public report path
 * (Static_Site_Importer_Block_Theme_Scorecard::from_import) on a real theme
 * directory with WordPress's block parser.
 */
define( 'ABSPATH', __DIR__ . '/' );
function apply_filters( $hook, $value, ...$args ) { return isset( $GLOBALS['scorecard_filters'][ $hook ] ) ? $GLOBALS['scorecard_filters'][ $hook ]( $value ) : $value; }
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( require __DIR__ . '/fixtures/wordpress-core-root.php' );
require_once __DIR__ . '/../includes/class-static-site-importer-block-theme-scorecard.php';
function get_post( $id ) { return $GLOBALS['scorecard_posts'][ $id ] ?? null; }
function get_posts( $args ) { return 'wp_navigation' === ( $args['post_type'] ?? '' ) ? $GLOBALS['saved_navigation'] : array(); }
function theme_checks_assert( $condition, $message ) { if ( ! $condition ) { throw new RuntimeException( $message ); } }

$root = sys_get_temp_dir() . '/ssi-scorecard-theme-checks-' . bin2hex( random_bytes( 6 ) );
$GLOBALS['saved_navigation'] = array( 7 );
$shell = '<!-- wp:template-part {"slug":"header","area":"header"} /--><!-- wp:post-content /--><!-- wp:template-part {"slug":"footer","area":"footer"} /-->';

/** Write a theme with the given templates and header part, then score it through from_import. */
function theme_checks_score( string $dir, array $templates, string $header, array $pages, array $report = array() ): array {
	if ( ! is_dir( $dir ) ) { mkdir( $dir . '/templates', 0777, true ); mkdir( $dir . '/parts' ); }
	foreach ( glob( $dir . '/templates/*.html' ) as $file ) { unlink( $file ); }
	foreach ( $templates as $slug => $markup ) { file_put_contents( $dir . '/templates/' . $slug . '.html', $markup ); }
	file_put_contents( $dir . '/parts/header.html', $header );
	file_put_contents( $dir . '/parts/footer.html', '<!-- wp:paragraph --><p>Footer</p><!-- /wp:paragraph -->' );
	$wordpress = array();
	foreach ( $pages as $index => $page ) {
		$GLOBALS['scorecard_posts'][ $index + 1 ] = (object) array( 'post_type' => $page['post_type'], 'post_name' => '', 'post_content' => $page['content'] );
		$wordpress[] = array( 'id' => $index + 1, 'source_path' => $page['route'] );
	}
	$report['source_of_truth']['desired']['pages'] = array_map( static fn( array $page ): array => array( 'route' => $page['route'], 'post_type' => $page['post_type'], 'slug' => $page['slug'] ), $pages );
	$report['materialization_receipt']             = array_merge( $report['materialization_receipt'] ?? array(), array( 'theme' => array( 'dir' => $dir ), 'wordpress' => $wordpress ) );
	return Static_Site_Importer_Block_Theme_Scorecard::from_import( $report )['checks'];
}

$paragraph = '<!-- wp:paragraph --><p>Body</p><!-- /wp:paragraph -->';
$nav       = '<!-- wp:navigation {"ref":7} /-->';
$pages     = array(
	array( 'route' => '/', 'post_type' => 'page', 'slug' => 'home', 'content' => $paragraph ),
	array( 'route' => '/about/', 'post_type' => 'page', 'slug' => 'about', 'content' => $paragraph ),
	array( 'route' => '/blog/hello/', 'post_type' => 'post', 'slug' => 'hello', 'content' => $paragraph ),
);
$archive = array( 'materialization_receipt' => array( 'completed' => array( 'taxonomy_entities' => array( array( 'taxonomy' => 'category', 'slug' => 'news', 'archive_route' => '/category/news/' ) ) ) ) );

try {
	$dir = $root . '/theme';

	// Template coverage: a page type served only by a generic fallback fails,
	// once, naming its routes and what they resolve to.
	$checks   = theme_checks_score( $dir, array( 'index' => $shell, 'page' => $shell ), $nav, $pages, $archive );
	$coverage = $checks['template_hierarchy'];
	theme_checks_assert( 'fail' === $coverage['status'], 'Posts and category archives served by index fail coverage' );
	theme_checks_assert(
		array(
			array( 'page_type' => 'post', 'routes' => array( '/blog/hello/' ), 'expected' => array( 'single-post', 'single' ), 'resolved' => array( '/blog/hello/' => 'index' ) ),
			array( 'page_type' => 'taxonomy:category', 'routes' => array( '/category/news/' ), 'expected' => array( 'category', 'archive' ), 'resolved' => array( '/category/news/' => 'index' ) ),
		) === $coverage['measured']['uncovered_page_types'],
		'Uncovered page types: ' . json_encode( $coverage['measured']['uncovered_page_types'] )
	);
	theme_checks_assert( array( 'page' => 2, 'post' => 1, 'taxonomy:category' => 1 ) === $coverage['measured']['page_types'], 'Routes per page type' );
	$checks = theme_checks_score( $dir, array( 'index' => $shell, 'page' => $shell, 'single' => $shell, 'archive' => $shell ), $nav, $pages, $archive );
	theme_checks_assert( 'pass' === $checks['template_hierarchy']['status'], 'single and archive templates cover posts and archives' );
	// A static front page falls through front-page to its page template; a
	// theme with only home and index serves it from the generic fallback.
	$checks = theme_checks_score( $dir, array( 'home' => $shell, 'page' => $shell, 'index' => $shell ), $nav, array_slice( $pages, 0, 2 ) );
	theme_checks_assert( 'pass' === $checks['template_hierarchy']['status'], 'Front page resolves to page' );
	$checks = theme_checks_score( $dir, array( 'home' => $shell, 'index' => $shell ), $nav, array_slice( $pages, 0, 1 ) );
	theme_checks_assert( array( '/' => 'index' ) === $checks['template_hierarchy']['measured']['uncovered_page_types'][0]['resolved'], 'Front page served by index fails' );
	// A theme can choose its own template for new pages. It serves pages once
	// theme.json declares it for them, and is unknown until then.
	$GLOBALS['scorecard_filters']['page_template_hierarchy'] = static fn( array $slugs ): array => array_merge( array( 'new-page' ), $slugs );
	$templates = array( 'index' => $shell, 'page' => $shell, 'new-page' => $shell );
	foreach ( array( 'post' => 'fail', 'page' => 'pass' ) as $post_type => $status ) {
		file_put_contents( $dir . '/theme.json', json_encode( array( 'version' => 3, 'customTemplates' => array( array( 'name' => 'new-page', 'title' => 'New page', 'postTypes' => array( $post_type ) ) ) ) ) );
		$checks = theme_checks_score( $dir, $templates, $nav, array_slice( $pages, 1, 1 ) );
		theme_checks_assert( $status === $checks['template_hierarchy']['status'], "A chosen template declared for {$post_type} must {$status} page coverage" );
	}
	unlink( $dir . '/theme.json' );
	$GLOBALS['scorecard_filters'] = array();

	// Navigation: a navigation block without a saved menu fails, whether it has
	// no ref or references a menu that is not saved.
	$templates = array( 'index' => $shell, 'page' => $shell );
	$checks    = theme_checks_score( $dir, $templates, $nav, array_slice( $pages, 0, 2 ) );
	theme_checks_assert( 'not_measured' === $checks['navigation']['status'] && array() === $checks['navigation']['measured']['unsaved_navigation_refs'], 'A saved menu with no plan menu count stays unmeasured' );
	$checks = theme_checks_score( $dir, $templates, '<!-- wp:navigation /-->', array_slice( $pages, 0, 2 ) );
	theme_checks_assert( 'fail' === $checks['navigation']['status'] && 1 === $checks['navigation']['measured']['navigation_blocks_without_ref'], 'Inline navigation fails' );
	$GLOBALS['saved_navigation'] = array();
	$checks                      = theme_checks_score( $dir, $templates, $nav, array_slice( $pages, 0, 2 ) );
	theme_checks_assert( 'fail' === $checks['navigation']['status'] && array( 7 ) === $checks['navigation']['measured']['unsaved_navigation_refs'], 'A ref to no saved menu fails' );
	$GLOBALS['saved_navigation'] = array( 7 );

	// Literal style values: colors and fonts on blocks should be presets.
	$styled = '<!-- wp:paragraph {"textColor":"contrast","style":{"color":{"background":"#e6a756"},"typography":{"fontSize":"2.5rem"}}} --><p>A</p><!-- /wp:paragraph -->'
		. '<!-- wp:paragraph {"style":{"color":{"text":"#e6a756","background":"var:preset|color|base"},"border":{"color":"inherit"}}} --><p>B</p><!-- /wp:paragraph -->';
	$checks = theme_checks_score( $dir, $templates, $nav, array( array( 'route' => '/', 'post_type' => 'page', 'slug' => 'home', 'content' => $styled ) ) );
	$tokens = $checks['design_tokens']['measured'];
	theme_checks_assert( 'fail' === $checks['design_tokens']['status'] && 2 === $tokens['preset_style_values'] && 3 === $tokens['literal_style_values'] && 0.6 === $tokens['literal_style_share'], 'Literal style share: ' . json_encode( $tokens ) );
	theme_checks_assert( array( array( 'value' => '#e6a756', 'count' => 2 ), array( 'value' => '2.5rem', 'count' => 1 ) ) === $tokens['top_literal_values'], 'Most frequent literal values' );
	theme_checks_assert( 0.1 === $checks['design_tokens']['pass_threshold']['literal_style_share_max'], 'Literal share limit' );

	// A tint theme.json computes from a palette color follows that color, as a
	// preset does. A custom color with a fixed value, or none, is a literal.
	$custom = static fn( string $slug ): string => '<!-- wp:paragraph {"style":{"color":{"text":"var(--wp--custom--color--' . $slug . ')"}}} --><p>C</p><!-- /wp:paragraph -->';
	file_put_contents( $dir . '/theme.json', json_encode( array( 'settings' => array( 'custom' => array( 'color' => array( 'accent-1-alpha-60' => 'color-mix(in srgb, var(--wp--preset--color--accent-1) 60%, transparent)', 'fixed' => '#123456' ) ) ) ) ) );
	$tokens = theme_checks_score( $dir, $templates, $nav, array( array( 'route' => '/', 'post_type' => 'page', 'slug' => 'home', 'content' => $custom( 'accent-1-alpha-60' ) . $custom( 'fixed' ) . $custom( 'missing' ) ) ) )['design_tokens']['measured'];
	unlink( $dir . '/theme.json' );
	theme_checks_assert( 1 === $tokens['preset_style_values'] && 2 === $tokens['literal_style_values'], 'Only a tint of a preset counts as a preset reference: ' . json_encode( $tokens ) );

	// Shell landmarks: a page carrying its own site header fails; an article's
	// or section's own header is content, and so is a page's introductory
	// header that holds the page title and no site navigation or identity.
	$landmark = '<!-- wp:group {"tagName":"header"} --><header class="wp-block-group"><!-- wp:paragraph --><p>Site</p><!-- /wp:paragraph --></header><!-- /wp:group -->';
	$section  = '<!-- wp:group {"tagName":"section"} --><section class="wp-block-group">' . $landmark . '</section><!-- /wp:group -->';
	$title    = '<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">Page title</h1><!-- /wp:heading -->';
	$intro    = '<!-- wp:group {"tagName":"header"} --><header class="wp-block-group"><!-- wp:group --><div class="wp-block-group">' . $title . '<!-- wp:paragraph --><p>Intro</p><!-- /wp:paragraph --></div><!-- /wp:group --></header><!-- /wp:group -->';
	$with_nav = str_replace( '<!-- wp:paragraph --><p>Intro</p><!-- /wp:paragraph -->', $nav, $intro );
	$logo     = str_replace( '<!-- wp:paragraph --><p>Intro</p><!-- /wp:paragraph -->', '<!-- wp:site-logo /-->', $intro );
	$subtitle = str_replace( array( '"level":1', 'h1' ), array( '"level":2', 'h2' ), $intro );
	// A header after the page title that heads a later section is content too,
	// unless it carries a site header's navigation, identity or home link.
	$fails    = array( '/' => array( 'header' ) );
	$home     = str_replace( '<p>Intro</p>', '<p><a href="https://example.test/">Site</a></p>', $subtitle );
	$hero     = '<!-- wp:group {"tagName":"section"} --><section class="wp-block-group">' . $title . '</section><!-- /wp:group -->';
	$sections = array(
		array( $intro . $subtitle, 'pass', array() ),
		array( $hero . $subtitle, 'pass', array() ),
		array( $subtitle . $intro, 'fail', $fails ),
		array( $intro . $landmark, 'fail', $fails ),
		array( $intro . $home, 'fail', $fails ),
		array( $intro . str_replace( '<!-- wp:paragraph --><p>Intro</p><!-- /wp:paragraph -->', $nav, $subtitle ), 'fail', $fails ),
		array( $intro . str_replace( array( '"tagName":"header"', '<header', '</header>' ), array( '"tagName":"footer"', '<footer', '</footer>' ), $subtitle ), 'fail', array( '/' => array( 'footer' ) ) ),
	);
	foreach ( array_merge( $sections, array( array( $landmark, 'fail', array( '/' => array( 'header' ) ) ), array( $section, 'pass', array() ), array( $intro, 'pass', array() ), array( $with_nav, 'fail', array( '/' => array( 'header' ) ) ), array( $logo, 'fail', array( '/' => array( 'header' ) ) ), array( $subtitle, 'fail', array( '/' => array( 'header' ) ) ) ) ) as list( $content, $status, $landmarks ) ) {
		$checks = theme_checks_score( $dir, $templates, $nav, array( array( 'route' => '/', 'post_type' => 'page', 'slug' => 'home', 'content' => $content ) ) );
		theme_checks_assert( $status === $checks['shared_shell']['status'] && $landmarks === $checks['shared_shell']['measured']['page_shell_landmarks'], 'Page shell landmarks: ' . json_encode( $checks['shared_shell']['measured'] ) );
	}
	// A bundle without a preview still has measurable style.css headers.
	$report = array(
		'theme_preview'            => array( 'status' => 'absent' ),
		'materialization_receipt' => array( 'theme' => array( 'dir' => $dir ) ),
	);
	$style = "/*\nTheme Name: Fixture\nDescription: Test theme\nRequires at least: 7.1\nTested up to: 7.2\nRequires PHP: 8.3\nLicense: GPL-2.0-or-later\n*/\n";
	file_put_contents( $dir . '/style.css', $style );
	$metadata = Static_Site_Importer_Block_Theme_Scorecard::from_import( $report )['checks']['theme_metadata'];
	theme_checks_assert( 'not_measured' === $metadata['status'] && 'Test theme' === $metadata['measured']['headers']['Description'], 'Complete headers are measured without failing for an absent preview' );
	theme_checks_assert( array_key_exists( 'screenshot_exists', $metadata['measured'] ) && null === $metadata['measured']['screenshot_exists'], 'Screenshot existence is not measured without an artifact preview' );

	$report['theme_preview']['status'] = 'materialized';
	$metadata                          = Static_Site_Importer_Block_Theme_Scorecard::from_import( $report )['checks']['theme_metadata'];
	theme_checks_assert( 'fail' === $metadata['status'] && false === $metadata['measured']['screenshot_exists'], 'A preview still requires the generated screenshot' );

	$report['theme_preview']['status'] = 'absent';
	foreach ( array( '', "Description: \n" ) as $description ) {
		file_put_contents( $dir . '/style.css', str_replace( "Description: Test theme\n", $description, $style ) );
		$metadata = Static_Site_Importer_Block_Theme_Scorecard::from_import( $report )['checks']['theme_metadata'];
		theme_checks_assert( 'fail' === $metadata['status'] && '' === $metadata['measured']['headers']['Description'], 'Missing or empty headers fail even without an artifact preview' );
	}
	echo "Block theme scorecard theme checks smoke passed\n";
} finally {
	if ( is_dir( $root ) ) { $iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ); foreach ( $iterator as $file ) { $file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() ); } rmdir( $root ); }
}
