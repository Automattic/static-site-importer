<?php
/** Real on-disk theme scorecard regression; WordPress's actual block parser. */
define( 'ABSPATH', __DIR__ . '/' );
function apply_filters( $hook, $value, ...$args ) { return $value; }
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( require __DIR__ . '/fixtures/wordpress-core-root.php' );
require_once __DIR__ . '/../includes/class-static-site-importer-block-theme-scorecard.php';
require_once __DIR__ . '/../includes/class-static-site-importer-import-report.php';
require_once __DIR__ . '/../includes/class-static-site-importer-diagnostic-projection.php';
require_once __DIR__ . '/../includes/class-static-site-importer-interaction-inventory.php';
require_once __DIR__ . '/../includes/class-static-site-importer-stylesheet-diagnostics.php';
foreach ( array( 'report-diagnostics', 'diagnostic-loss-classes', 'visual-parity-oracle' ) as $ssi_class ) { require_once __DIR__ . '/../includes/class-static-site-importer-' . $ssi_class . '.php'; }
function get_post( $id ) { return $GLOBALS['scorecard_posts'][ $id ] ?? null; }
function get_page_template_slug( $id ) { return $GLOBALS['scorecard_templates'][ $id ] ?? ''; }
function scorecard_assert( $condition, $message ) { if ( ! $condition ) { throw new RuntimeException( $message ); } }
$root = sys_get_temp_dir() . '/ssi-scorecard-' . bin2hex( random_bytes( 6 ) );
$header = '<!-- wp:group --><header><!-- wp:navigation {"ref":7} /--></header><!-- /wp:group -->';
$footer = '<!-- wp:paragraph --><p>Footer</p><!-- /wp:paragraph -->';
$template = '<!-- wp:template-part {"slug":"header","area":"header"} /--><!-- wp:post-content /--><!-- wp:template-part {"slug":"footer","area":"footer"} /-->';
$context = array( 'source_css_bytes' => 1000, 'distinct_menus' => 1, 'design_system' => array( 'metrics' => array( 'preset_share' => 0.8 ) ) );
$routes = array( array( 'route' => '/', 'post_content' => '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->' ) );
try {
	foreach ( array( 'good', 'bad' ) as $name ) {
		$dir = $root . '/' . $name; mkdir( $dir . '/templates', 0777, true ); mkdir( $dir . '/parts' );
		file_put_contents( $dir . '/templates/index.html', $template ); file_put_contents( $dir . '/templates/page.html', $template );
		file_put_contents( $dir . '/parts/header.html', $header ); file_put_contents( $dir . '/parts/footer.html', $footer );
		file_put_contents( $dir . '/style.css', "/*\nTheme Name: Good\nDescription: Test\nRequires at least: 6.0\nTested up to: 6.8\nRequires PHP: 8.0\nLicense: GPL-2.0-or-later\n*/\n" );
		file_put_contents( $dir . '/functions.php', '<?php' ); file_put_contents( $dir . '/screenshot.png', base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=' ) );
		file_put_contents( $dir . '/theme.json', json_encode( array( 'version' => 3, 'settings' => array( 'appearanceTools' => true, 'layout' => array( 'contentSize' => '720px' ), 'color' => array( 'palette' => array( array( 'slug' => 'black', 'color' => '#000' ) ) ), 'typography' => array( 'fontFamilies' => array( array( 'slug' => 'sans', 'fontFamily' => 'sans-serif' ) ), 'fontSizes' => array( array( 'slug' => 'small', 'size' => '1rem' ) ) ), 'spacing' => array( 'spacingSizes' => array( array( 'slug' => 'small', 'size' => '1rem' ) ) ) ), 'styles' => array( 'elements' => array( 'link' => array( 'color' => array( 'text' => '#000' ) ), 'button' => array( 'border' => array( 'radius' => '2px' ) ), 'heading' => array( 'typography' => array( 'fontWeight' => '700' ) ) ), 'blocks' => array( 'core/paragraph' => array( 'spacing' => array( 'margin' => array( 'bottom' => '1rem' ) ) ) ) ) ) ) );
	}
	foreach ( array(
		'footer-only referenced' => array( false, true, 'pass', array(), array() ),
		'footer-only unreferenced' => array( false, false, 'fail', array( 'index' ), array( 'footer' ) ),
		'header and footer missing header reference' => array( true, true, 'fail', array( 'index' ), array( 'header' ) ),
	) as $name => list( $has_header, $references_footer, $status, $missing_shell, $unreferenced ) ) {
		$dir = $root . '/' . $name; mkdir( $dir . '/templates', 0777, true ); mkdir( $dir . '/parts' );
		file_put_contents( $dir . '/parts/footer.html', $footer );
		if ( $has_header ) { file_put_contents( $dir . '/parts/header.html', $header ); }
		file_put_contents( $dir . '/templates/index.html', '<!-- wp:post-content /-->' . ( $references_footer ? '<!-- wp:template-part {"slug":"footer","area":"footer"} /-->' : '' ) );
		$shell = Static_Site_Importer_Block_Theme_Scorecard::measure( $dir, $routes, $context )['checks']['shared_shell'];
		scorecard_assert( $status === $shell['status'], $name . ': shared shell status' );
		scorecard_assert( $missing_shell === $shell['measured']['templates_missing_shell'], $name . ': missing shell templates' );
		scorecard_assert( $unreferenced === $shell['measured']['unreferenced_parts'], $name . ': unreferenced parts' );
		scorecard_assert( array() === $shell['measured']['duplicated_parts_by_route'], $name . ': no duplicated parts' );
	}
	// A pinned layer every template wraps around the header is stored once as
	// a part holding the header reference. WordPress renders that nested
	// reference, so each template still renders the shared header.
	$dir = $root . '/header-in-frame-layer'; mkdir( $dir . '/templates', 0777, true ); mkdir( $dir . '/parts' );
	file_put_contents( $dir . '/parts/header.html', $header ); file_put_contents( $dir . '/parts/footer.html', $footer );
	file_put_contents( $dir . '/parts/frame-chrome.html', '<!-- wp:group {"className":"pinned"} --><div class="wp-block-group pinned"><!-- wp:template-part {"slug":"header","area":"header"} /--></div><!-- /wp:group -->' );
	file_put_contents( $dir . '/theme.json', json_encode( array( 'version' => 3, 'templateParts' => array( array( 'name' => 'header', 'area' => 'header' ), array( 'name' => 'footer', 'area' => 'footer' ), array( 'name' => 'frame-chrome', 'area' => 'uncategorized' ) ) ) ) );
	foreach ( array( 'index', 'page' ) as $slug ) { file_put_contents( $dir . '/templates/' . $slug . '.html', '<!-- wp:template-part {"slug":"frame-chrome"} /--><!-- wp:post-content /--><!-- wp:template-part {"slug":"footer","area":"footer"} /-->' ); }
	$shell = Static_Site_Importer_Block_Theme_Scorecard::measure( $dir, $routes, $context )['checks']['shared_shell'];
	scorecard_assert( 'pass' === $shell['status'] && array() === $shell['measured']['templates_missing_shell'] && array() === $shell['measured']['unreferenced_parts'], 'A header referenced through a frame layer part is shared: ' . json_encode( $shell['measured'] ) );
	scorecard_assert( 1 === $shell['measured']['header_variants'], 'A nested header reference is one header variant' );
	// Reduced output of #3057: route-current navigation remains page-owned,
	// while the footer alone is extracted. Exercise the public measurement API.
	foreach ( array(
		'retained incomplete header' => array( 'incomplete', 'nav', 2, false, 'fail', 1 ),
		'retained non-shell content' => array( 'incomplete', 'section', 2, false, 'pass', 0 ),
		'retained ambiguous header' => array( 'ambiguous', 'header', 2, false, 'fail', 1 ),
		'retained footer' => array( 'runtime_binding', 'footer', 2, false, 'fail', 1 ),
		'single route' => array( 'only_content', 'nav', 1, false, 'pass', 0 ),
		'extracted header' => array( '', 'nav', 2, true, 'pass', 0 ),
		'no retention evidence' => array( '', 'nav', 2, false, 'pass', 0 ),
	) as $name => list( $reason, $tag, $route_count, $extracted, $status, $retained ) ) {
		$shell_routes = array();
		foreach ( array_slice( array( '/', '/about/' ), 0, $route_count ) as $path ) {
			$shell_routes[] = array( 'route' => $path, 'post_content' => ( $extracted ? '' : '<!-- wp:group {"tagName":"' . $tag . '","metadata":{"name":"Navigation"}} --><' . $tag . '><a href="' . $path . '" class="active">Current</a></' . $tag . '><!-- /wp:group -->' ) . '<!-- wp:paragraph --><p>Body</p><!-- /wp:paragraph -->' );
		}
		$shell_context = $context;
		$shell_context['diagnostics'] = $reason ? array( array( 'code' => 'wordpress_site_plan_shell_retained_' . $reason ) ) : array();
		$shell = Static_Site_Importer_Block_Theme_Scorecard::measure( $root . ( $extracted ? '/good' : '/footer-only referenced' ), $shell_routes, $shell_context )['checks']['shared_shell'];
		scorecard_assert( $status === $shell['status'], $name . ': shared shell status (observed ' . $shell['status'] . ')' );
		scorecard_assert( $retained === $shell['measured']['retained_shell_areas'], $name . ': retained shell areas' );
		scorecard_assert( 0 === $shell['pass_threshold']['retained_shell_areas'], $name . ': retained shell threshold' );
		$wordpress = array();
		foreach ( $shell_routes as $id => $route ) {
			$GLOBALS['scorecard_posts'][ $id + 1 ] = (object) array( 'post_type' => 'page', 'post_name' => '', 'post_content' => $route['post_content'] );
			$wordpress[] = array( 'id' => $id + 1, 'source_path' => $route['route'] );
		}
		$import_shell = Static_Site_Importer_Block_Theme_Scorecard::from_import( array(
			'diagnostics' => $shell_context['diagnostics'],
			'materialization_receipt' => array( 'theme' => array( 'dir' => $root . ( $extracted ? '/good' : '/footer-only referenced' ) ), 'wordpress' => $wordpress ),
		) )['checks']['shared_shell'];
		scorecard_assert( $shell === $import_shell, $name . ': import forwards retention evidence' );
	}
	// Each page heads its own `main` with a header of its own design. One
	// template carries the page's `main` and renders the content inside it;
	// another page keeps its `main` in the content. Neither header is a site
	// shell landmark, while a top-level header in a bare template still is.
	$dir = $root . '/sectioned content slot'; mkdir( $dir . '/templates', 0777, true ); mkdir( $dir . '/parts' );
	file_put_contents( $dir . '/parts/footer.html', $footer );
	file_put_contents( $dir . '/templates/index.html', '<!-- wp:post-content /--><!-- wp:template-part {"slug":"footer","area":"footer"} /-->' );
	file_put_contents( $dir . '/templates/page-one.html', '<!-- wp:group {"tagName":"main"} --><main class="wp-block-group"><!-- wp:post-content /--><!-- wp:template-part {"slug":"footer","area":"footer"} /--></main><!-- /wp:group -->' );
	$own_header = static fn( string $text ): string => '<!-- wp:group {"tagName":"header"} --><header class="wp-block-group"><!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph --></header><!-- /wp:group -->';
	$sectioned_routes = array(
		array( 'route' => 'one/index.html', 'post_type' => 'page', 'slug' => 'one', 'post_content' => $own_header( 'Back' ) . '<!-- wp:paragraph --><p>One</p><!-- /wp:paragraph -->' ),
		array( 'route' => 'two/index.html', 'post_type' => 'page', 'slug' => 'two', 'post_content' => '<!-- wp:group {"tagName":"main"} --><main class="wp-block-group">' . $own_header( 'Brand' ) . '<!-- wp:paragraph --><p>Two</p><!-- /wp:paragraph --></main><!-- /wp:group -->' ),
	);
	$sectioned_context = $context + array( 'diagnostics' => array( array( 'code' => 'wordpress_site_plan_shell_retained_ambiguous', 'area' => 'header' ) ) );
	$shell = Static_Site_Importer_Block_Theme_Scorecard::measure( $dir, $sectioned_routes, $sectioned_context )['checks']['shared_shell'];
	scorecard_assert( array() === $shell['measured']['page_shell_landmarks'] && 0 === $shell['measured']['retained_shell_areas'] && 'pass' === $shell['status'], 'Headers inside the rendered main are not site shell landmarks: ' . json_encode( $shell['measured'] ) );
	$sectioned_routes[1]['post_content'] = $own_header( 'Brand' ) . '<!-- wp:paragraph --><p>Two</p><!-- /wp:paragraph -->';
	$shell = Static_Site_Importer_Block_Theme_Scorecard::measure( $dir, $sectioned_routes, $sectioned_context )['checks']['shared_shell'];
	scorecard_assert( array( 'two/index.html' => array( 'header' ) ) === $shell['measured']['page_shell_landmarks'] && 'fail' === $shell['status'], 'A header the bare template renders at top level is a page shell landmark: ' . json_encode( $shell['measured'] ) );
	$sectioned_routes[] = array( 'route' => 'three/index.html', 'post_type' => 'page', 'slug' => 'three', 'post_content' => $own_header( 'Brand' ) );
	$shell = Static_Site_Importer_Block_Theme_Scorecard::measure( $dir, $sectioned_routes, $sectioned_context )['checks']['shared_shell'];
	scorecard_assert( 1 === $shell['measured']['retained_shell_areas'], 'Retained headers the bare template renders at top level still count: ' . json_encode( $shell['measured'] ) );
	// A header built from plain boxes has no landmark tag. The plan names the
	// pages it kept that header on, and the pages render the same saved menu.
	$box_header = static fn( string $current, string $attrs = '{"ref":7}', string $tag = 'div' ): string => '<!-- wp:group {"tagName":"' . $tag . '"} --><' . $tag . ' class="wp-block-group"><!-- wp:paragraph {"className":"' . $current . '"} --><p class="' . $current . '"><a href="/">Example</a></p><!-- /wp:paragraph --><!-- wp:navigation ' . $attrs . ' /--></' . $tag . '><!-- /wp:group -->';
	foreach ( array(
		'the same menu on two pages' => array( array( $box_header( 'current' ), $box_header( '' ) ), array( 'one.html', 'two.html' ), 'footer-only referenced', 1 ),
		'one page' => array( array( $box_header( '' ) ), array( 'one.html' ), 'footer-only referenced', 0 ),
		'a different menu on each page' => array( array( $box_header( '' ), $box_header( '', '{"ref":8}' ) ), array( 'one.html', 'two.html' ), 'footer-only referenced', 0 ),
		'links that name no saved menu' => array( array( $box_header( '', '{}' ), $box_header( '', '{}' ) ), array( 'one.html', 'two.html' ), 'footer-only referenced', 0 ),
		'a menu the plan ties to no header' => array( array( $box_header( '' ), $box_header( '' ) ), array(), 'footer-only referenced', 0 ),
		'a menu in a side column' => array( array( $box_header( '', '{"ref":7}', 'aside' ), $box_header( '', '{"ref":7}', 'aside' ) ), array( 'one.html', 'two.html' ), 'footer-only referenced', 0 ),
		'a menu beside a shared header part' => array( array( $box_header( '' ), $box_header( '' ) ), array( 'one.html', 'two.html' ), 'good', 0 ),
	) as $name => list( $contents, $sources, $theme, $retained ) ) {
		$menu_routes = array();
		foreach ( $contents as $index => $content ) {
			$menu_routes[] = array( 'route' => array( 'one.html', 'two.html' )[ $index ], 'post_content' => $content . '<!-- wp:paragraph --><p>Body</p><!-- /wp:paragraph -->' );
		}
		$diagnostic = array( 'code' => 'wordpress_site_plan_shell_retained_ambiguous', 'area' => 'header', 'provenance' => array( 'sources' => array_fill_keys( $sources, 'hash' ) ) );
		$shell      = Static_Site_Importer_Block_Theme_Scorecard::measure( $root . '/' . $theme, $menu_routes, $context + array( 'diagnostics' => array( $diagnostic ) ) )['checks']['shared_shell'];
		scorecard_assert( $retained === $shell['measured']['retained_shell_areas'] && ( $retained ? 'fail' : 'pass' ) === $shell['status'], 'Retained header, ' . $name . ': ' . json_encode( $shell['measured'] ) );
	}
	// Plan evidence exempts only the listed templates and shell areas.
	$dir = $root . '/shell exclusions'; mkdir( $dir . '/templates', 0777, true ); mkdir( $dir . '/parts' );
	file_put_contents( $dir . '/templates/index.html', $template );
	file_put_contents( $dir . '/parts/header.html', $header ); file_put_contents( $dir . '/parts/footer.html', $footer );
	foreach ( array( 'page-excluded', 'page-stray' ) as $slug ) { file_put_contents( $dir . '/templates/' . $slug . '.html', '<!-- wp:post-content /-->' ); }
	foreach ( array( array( 'header', 'footer' ), array( 'header' ), array() ) as $excluded_areas ) {
		$exclusions = array_fill_keys( $excluded_areas, array( 'page-excluded' ) );
		$shell = Static_Site_Importer_Block_Theme_Scorecard::from_import( array(
			'materialization_receipt' => array( 'theme' => array( 'dir' => $dir ), 'scorecard_context' => array( 'shell_exclusions' => $exclusions ) ),
		) )['checks']['shared_shell'];
		$expected_missing = 2 === count( $excluded_areas ) ? array( 'page-stray' ) : array( 'page-excluded', 'page-stray' );
		scorecard_assert( $expected_missing === $shell['measured']['templates_missing_shell'], 'Import honors only area-specific shell exclusions' );
		scorecard_assert( 'fail' === $shell['status'], 'Unexcluded shell-less template still fails' );
	}
	unlink( $dir . '/templates/page-stray.html' );
	$shell = Static_Site_Importer_Block_Theme_Scorecard::from_import( array(
		'materialization_receipt' => array( 'theme' => array( 'dir' => $dir ), 'scorecard_context' => array( 'shell_exclusions' => array( 'header' => array( 'page-excluded' ), 'footer' => array( 'page-excluded' ) ) ) ),
	) )['checks']['shared_shell'];
	scorecard_assert( 'pass' === $shell['status'], 'Excluded shell-less template passes' );
	// Reduced import whose shared shell is kept inline in each route's wrapper:
	// the plan binds it by source path, so its placement lists no template
	// exclusions. Two legal pages share header and footer; the sign-in page has
	// neither in its source and renders from a template of its own. Only the
	// shell extraction's `missing` exclusions say so.
	$dir = $root . '/source shell-less'; mkdir( $dir . '/templates', 0777, true ); mkdir( $dir . '/parts' );
	file_put_contents( $dir . '/parts/header.html', $header ); file_put_contents( $dir . '/parts/footer.html', $footer );
	foreach ( array( 'index', 'page' ) as $slug ) { file_put_contents( $dir . '/templates/' . $slug . '.html', $template ); }
	foreach ( array( 'page-shared-auth', 'page-stray' ) as $slug ) { file_put_contents( $dir . '/templates/' . $slug . '.html', '<!-- wp:post-content /-->' ); }
	$pages = array(
		11 => array( 'website/privacy/index.html', 'privacy', '' ),
		12 => array( 'website/cookies/index.html', 'cookies', '' ),
		13 => array( 'website/sign-in/index.html', 'sign-in', 'page-shared-auth' ),
		14 => array( 'website/sign-up/index.html', 'sign-up', 'page-shared-auth' ),
		15 => array( 'website/stray/index.html', 'stray', 'page-stray' ),
	);
	$wordpress = array();
	foreach ( $pages as $id => list( $source_path, $slug, $page_template ) ) {
		$GLOBALS['scorecard_posts'][ $id ]     = (object) array( 'post_type' => 'page', 'post_name' => $slug, 'post_content' => '<!-- wp:paragraph --><p>' . $slug . '</p><!-- /wp:paragraph -->' );
		$GLOBALS['scorecard_templates'][ $id ] = $page_template;
		$wordpress[]                           = array( 'id' => $id, 'source_path' => $source_path );
	}
	$extracted = static fn( string $area, array $missing ): array => array(
		'code'       => 'wordpress_site_plan_shell_extracted',
		'area'       => $area,
		'exclusions' => array_map( static fn( string $path ): array => array( 'source_path' => $path, 'reason' => 'missing' ), $missing ),
	);
	foreach ( array(
		'both sign-in routes lack the shell' => array( array( 'website/sign-in/index.html', 'website/sign-up/index.html' ), array( 'page-stray' ) ),
		'one sign-in route lacks the shell'  => array( array( 'website/sign-in/index.html' ), array( 'page-shared-auth', 'page-stray' ) ),
	) as $name => list( $missing, $expected_missing ) ) {
		$shell = Static_Site_Importer_Block_Theme_Scorecard::from_import( array(
			'diagnostics'             => array( $extracted( 'header', $missing ), $extracted( 'footer', $missing ) ),
			'materialization_receipt' => array( 'theme' => array( 'dir' => $dir ), 'wordpress' => $wordpress ),
		) )['checks']['shared_shell'];
		scorecard_assert( $expected_missing === $shell['measured']['templates_missing_shell'], $name . ': templates missing shell ' . json_encode( $shell['measured']['templates_missing_shell'] ) );
		scorecard_assert( 'fail' === $shell['status'], $name . ': a template whose routes carry the shell in source still fails' );
	}
	// Only the area the source lacks is exempt.
	$shell = Static_Site_Importer_Block_Theme_Scorecard::from_import( array(
		'diagnostics'             => array( $extracted( 'header', array( 'website/sign-in/index.html', 'website/sign-up/index.html' ) ) ),
		'materialization_receipt' => array( 'theme' => array( 'dir' => $dir ), 'wordpress' => $wordpress ),
	) )['checks']['shared_shell'];
	scorecard_assert( array( 'page-shared-auth', 'page-stray' ) === $shell['measured']['templates_missing_shell'], 'A source missing only the header still needs the footer' );
	unlink( $dir . '/templates/page-stray.html' );
	unset( $pages[15], $wordpress[4] );
	$shell = Static_Site_Importer_Block_Theme_Scorecard::from_import( array(
		'diagnostics'             => array( $extracted( 'header', array( 'website/sign-in/index.html', 'website/sign-up/index.html' ) ), $extracted( 'footer', array( 'website/sign-in/index.html', 'website/sign-up/index.html' ) ) ),
		'materialization_receipt' => array( 'theme' => array( 'dir' => $dir ), 'wordpress' => array_values( $wordpress ) ),
	) )['checks']['shared_shell'];
	scorecard_assert( 'pass' === $shell['status'], 'A template serving only source shell-less routes passes: ' . json_encode( $shell['measured'] ) );
	// A homepage whose source has no header renders through front-page.html,
	// which omits it too. page.html serves pages added later, so it needs the
	// header even when the homepage is the only imported page.
	$dir = $root . '/header-less homepage'; mkdir( $dir . '/templates', 0777, true ); mkdir( $dir . '/parts' );
	file_put_contents( $dir . '/parts/header.html', $header ); file_put_contents( $dir . '/parts/footer.html', $footer );
	$footer_only = '<!-- wp:post-content /--><!-- wp:template-part {"slug":"footer","area":"footer"} /-->';
	foreach ( array( 'index', 'single' ) as $slug ) { file_put_contents( $dir . '/templates/' . $slug . '.html', $template ); }
	$GLOBALS['scorecard_posts'][21] = (object) array( 'post_type' => 'page', 'post_name' => 'home', 'post_content' => '<!-- wp:paragraph --><p>Home</p><!-- /wp:paragraph -->' );
	foreach ( array(
		'front-page.html omits the header the homepage lacks' => array( 'wordpress_site_plan_shell_extracted', array( 'website/index.html' ), $template, $footer_only, array() ),
		'the header came from one post'                      => array( 'wordpress_site_plan_shell_entry_extracted', array( 'website/index.html' ), $template, $footer_only, array() ),
		'the homepage source has the header'                 => array( 'wordpress_site_plan_shell_extracted', array(), $template, $footer_only, array( 'front-page' ) ),
		'page.html omits the header'                         => array( 'wordpress_site_plan_shell_extracted', array( 'website/index.html' ), $footer_only, null, array( 'page' ) ),
	) as $name => list( $code, $missing, $page_template, $front_template, $expected_missing ) ) {
		file_put_contents( $dir . '/templates/page.html', $page_template );
		if ( null === $front_template ) { unlink( $dir . '/templates/front-page.html' ); } else { file_put_contents( $dir . '/templates/front-page.html', $front_template ); }
		$shell = Static_Site_Importer_Block_Theme_Scorecard::from_import( array(
			'diagnostics'             => array( array( 'code' => $code ) + $extracted( 'header', $missing ) ),
			'source_of_truth'         => array( 'desired' => array( 'pages' => array( array( 'route' => '/', 'post_type' => 'page', 'slug' => 'home' ) ) ) ),
			'materialization_receipt' => array( 'theme' => array( 'dir' => $dir ), 'wordpress' => array( array( 'id' => 21, 'source_path' => 'website/index.html' ) ) ),
		) )['checks']['shared_shell'];
		scorecard_assert( $expected_missing === $shell['measured']['templates_missing_shell'], $name . ': templates missing shell ' . json_encode( $shell['measured']['templates_missing_shell'] ) );
	}
	// The front-page template can leave the shared header at its authored
	// position in the assigned page. The same reference cannot fill a
	// missing shell if the template never renders the page content.
	$dir = $root . '/header-through-post-content'; mkdir( $dir . '/templates', 0777, true ); mkdir( $dir . '/parts' );
	file_put_contents( $dir . '/parts/header.html', $header ); file_put_contents( $dir . '/parts/footer.html', $footer );
	file_put_contents( $dir . '/templates/page.html', $template );
	$header_ref = '<!-- wp:template-part {"slug":"header","area":"header"} /-->';
	$report = array(
		'source_of_truth'         => array( 'desired' => array( 'pages' => array( array( 'route' => '/', 'post_type' => 'page', 'slug' => 'welcome' ) ) ) ),
		'materialization_receipt' => array( 'theme' => array( 'dir' => $dir ), 'wordpress' => array( array( 'id' => 22, 'source_path' => 'bakery/index.html' ) ) ),
	);
	foreach ( array(
		'direct header'       => array( $template, '', array() ),
		'header through slot' => array( $footer_only, $header_ref, array() ),
		'no content slot'     => array( '<!-- wp:template-part {"slug":"footer","area":"footer"} /-->', $header_ref, array( 'front-page' ) ),
	) as $name => list( $front_template, $content_prefix, $expected_missing ) ) {
		$GLOBALS['scorecard_posts'][22] = (object) array( 'post_type' => 'page', 'post_name' => 'welcome', 'post_content' => $content_prefix . '<!-- wp:paragraph --><p>Fresh bread daily.</p><!-- /wp:paragraph -->' );
		file_put_contents( $dir . '/templates/front-page.html', $front_template );
		$shell = Static_Site_Importer_Block_Theme_Scorecard::from_import( $report )['checks']['shared_shell'];
		scorecard_assert( $expected_missing === $shell['measured']['templates_missing_shell'], $name . ': only rendered shell references count' );
		scorecard_assert( ( $expected_missing ? 'fail' : 'pass' ) === $shell['status'], $name . ': shared shell status' );
	}
	$good = Static_Site_Importer_Block_Theme_Scorecard::measure( $root . '/good', $routes, $context );
	foreach ( $good['checks'] as $name => $check ) { scorecard_assert( 'pass' === $check['status'], 'Good theme: ' . $name ); }
	scorecard_assert( 1 === $good['checks']['navigation']['measured']['navigation_blocks_with_ref'], 'Navigation in part measured once' );
	scorecard_assert( 1 === $good['checks']['content_quality']['measured']['totals']['block_count'], 'Block count' );
	scorecard_assert( 1 === $good['checks']['shared_shell']['measured']['header_variants'], 'Header variants' );
	scorecard_assert( 0.8 === $good['checks']['design_tokens']['measured']['design_system_metrics']['preset_share'], 'Engine metrics reused' );
	scorecard_assert( filesize( $root . '/good/style.css' ) === $good['checks']['proportionate_assets']['measured']['theme_css_bytes'], 'CSS bytes' );
	$multi_route = Static_Site_Importer_Block_Theme_Scorecard::measure( $root . '/good', array_merge( $routes, array( array( 'route' => '/nested', 'post_content' => '<!-- wp:group --><div><!-- wp:paragraph --><p>Nested</p><!-- /wp:paragraph --></div><!-- /wp:group -->' ) ) ), $context );
	scorecard_assert( 2 === $multi_route['checks']['content_quality']['measured']['totals']['max_nesting_depth'], 'Total nesting depth is the maximum across routes, not the sum' );
	$provided = static fn( string $name ): array => Static_Site_Importer_Block_Theme_Scorecard::measure( $root . '/good', array( array( 'route' => '/form', 'post_content' => "<!-- wp:$name /-->" ) ), $context )['checks']['content_quality'];
	foreach ( array( 'jetpack/contact-form' => true, 'woocommerce/product-price' => true, 'jetpackish/form' => false, 'example-theme/card' => false ) as $name => $allowed ) {
		$quality = $provided( $name );
		scorecard_assert( ( $allowed ? 'pass' : 'fail' ) === $quality['status'] && (int) ! $allowed === $quality['measured']['totals']['custom_block_count'] && (int) $allowed === $quality['measured']['totals']['provider_block_count'], "Jetpack and WooCommerce blocks are no custom blocks: $name" );
	}
	// Core editor-owned styles are not debt; unrelated group styles still are.
	$native_styles = '<!-- wp:group --><div style="border:1px solid red"><!-- wp:image {"scale":"cover","width":"100%","height":"100%"} --><figure class="wp-block-image"><img src="photo.jpg" style="height:100%;object-fit:cover;width:100%" /></figure><!-- /wp:image --><!-- wp:paragraph --><p>A <mark style="background-color:#ff0" class="highlight has-inline-color">highlighted phrase</mark>.</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
	$quality = Static_Site_Importer_Block_Theme_Scorecard::measure( $root . '/good', array( array( 'route' => '/native-styles', 'post_content' => $native_styles ) ), $context )['checks']['content_quality'];
	foreach ( array( $quality['measured']['totals'], $quality['measured']['routes']['/native-styles'] ) as $metrics ) {
		scorecard_assert( 1 === $metrics['inline_style_attributes'], 'Only the group border counts as inline style debt' );
		scorecard_assert( 3 === $metrics['raw_inline_style_attributes'], 'Raw inline styles remain visible' );
	}
	scorecard_assert( array( 'route' => '/native-styles', 'value' => 1 ) === $quality['measured']['worst_routes']['inline_style_attributes'], 'Worst route uses gated styles' );
	// Element styles are expected for the elements the content renders, and
	// per-level heading styles style headings. Block styles are not required.
	$levels = $root . '/levels'; mkdir( $levels . '/templates', 0777, true ); mkdir( $levels . '/parts' );
	foreach ( array( 'templates/index.html', 'parts/header.html', 'parts/footer.html' ) as $file ) { copy( $root . '/good/' . $file, $levels . '/' . $file ); }
	file_put_contents( $levels . '/theme.json', json_encode( array( 'version' => 3, 'settings' => array( 'appearanceTools' => true ), 'styles' => array( 'elements' => array( 'h2' => array( 'typography' => array( 'fontWeight' => '400' ) ) ) ) ) ) );
	$heading = '<!-- wp:heading --><h2 class="wp-block-heading">Title</h2><!-- /wp:heading -->';
	$link    = '<!-- wp:paragraph --><p>Read <a href="/more">more</a></p><!-- /wp:paragraph -->';
	$button  = '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/go">Go</a></div><!-- /wp:button --></div><!-- /wp:buttons -->';
	foreach ( array( array( $heading, array() ), array( $heading . $link . $button, array( 'link', 'button' ) ) ) as list( $content, $unstyled ) ) {
		$theme_json = Static_Site_Importer_Block_Theme_Scorecard::measure( $levels, array( array( 'route' => '/', 'post_content' => $content ) ), $context )['checks']['theme_json'];
		scorecard_assert( $unstyled === $theme_json['measured']['unstyled_used'] && ( array() === $unstyled ? 'pass' : 'fail' ) === $theme_json['status'] && 0 === $theme_json['measured']['block_style_count'], 'theme_json expects styles for rendered elements: ' . json_encode( $unstyled ) );
	}
	// A theme that leaves the editor's appearance controls off fails, however
	// well its elements are styled. Layout sizes are reported either way.
	$controls_theme = json_decode( file_get_contents( $root . '/good/theme.json' ), true );
	foreach ( array( array( true, 'pass' ), array( false, 'fail' ), array( null, 'fail' ) ) as list( $tools, $status ) ) {
		$controls_theme['settings']['appearanceTools'] = $tools;
		file_put_contents( $levels . '/theme.json', json_encode( $controls_theme ) );
		$theme_json = Static_Site_Importer_Block_Theme_Scorecard::measure( $levels, array( array( 'route' => '/', 'post_content' => $heading . $link . $button ) ), $context )['checks']['theme_json'];
		scorecard_assert( $status === $theme_json['status'] && array() === $theme_json['measured']['unstyled_used'], 'theme_json requires appearance controls: ' . json_encode( $tools ) );
		scorecard_assert( true === $theme_json['pass_threshold']['appearance_tools'] && '720px' === $theme_json['measured']['content_size'] && null === $theme_json['measured']['wide_size'], 'Layout sizes are reported: ' . json_encode( $tools ) );
	}
	foreach ( array(
		'source and theme names' => array( 'eyebrow good-hero is-style-outline', 'pass', 0, 0, 1 ),
		'engine and digest names' => array( 'be-inline-geometry-0b1481a4e5f952a4 blocks-engine-subject eyebrow', 'fail', 2, 1, 0 ),
	) as $name => list( $class_name, $status, $engine, $opaque, $namespaced ) ) {
		$naming = Static_Site_Importer_Block_Theme_Scorecard::measure( $root . '/good', array( array( 'route' => '/', 'post_content' => '<!-- wp:paragraph {"className":"' . $class_name . '"} --><p class="' . $class_name . '">Hi</p><!-- /wp:paragraph -->' ) ), $context )['checks']['class_naming'];
		scorecard_assert( $status === $naming['status'] && $engine === $naming['measured']['engine_class_tokens'] && $opaque === $naming['measured']['opaque_class_tokens'] && $namespaced === $naming['measured']['theme_namespaced_tokens'], $name . ': class naming ' . json_encode( $naming['measured'] ) );
	}
	// A design system a person can choose from: few colors and sizes, each with
	// a readable name. A theme at the limits passes; one past any of them fails.
	$scale_theme = $root . '/scale'; mkdir( $scale_theme . '/templates', 0777, true ); mkdir( $scale_theme . '/parts' );
	foreach ( array( 'style.css', 'screenshot.png', 'templates/index.html', 'parts/header.html', 'parts/footer.html' ) as $file ) { copy( $root . '/good/' . $file, $scale_theme . '/' . $file ); }
	$scale_json = json_decode( file_get_contents( $root . '/good/theme.json' ), true );
	foreach ( array(
		'at the limits'      => array( 12, 10, 'Accent (Hover)', 'pass', 0 ),
		'too many colors'    => array( 13, 10, 'Accent', 'fail', 0 ),
		'too many sizes'     => array( 12, 11, 'Accent', 'fail', 0 ),
		'a formula for name' => array( 12, 10, 'Gray Shade (RGB(FROM VAR(--WP--PRESET--COLOR--ACCENT-2) CALC(R - 3) G B))', 'fail', 1 ),
	) as $name => list( $colors, $sizes, $label, $status, $formula_names ) ) {
		$scale_json['settings']['color']['palette'] = $scale_json['settings']['typography']['fontSizes'] = array();
		for ( $i = 0; $i < $colors; ++$i ) { $scale_json['settings']['color']['palette'][] = array( 'slug' => 'color-' . $i, 'name' => 0 === $i ? $label : 'Color ' . $i, 'color' => '#0000' . sprintf( '%02d', $i ) ); }
		for ( $i = 0; $i < $sizes; ++$i ) { $scale_json['settings']['typography']['fontSizes'][] = array( 'slug' => 'size-' . $i, 'name' => 'Size ' . $i, 'size' => ( 12 + $i ) . 'px' ); }
		file_put_contents( $scale_theme . '/theme.json', json_encode( $scale_json ) );
		$checks = Static_Site_Importer_Block_Theme_Scorecard::measure( $scale_theme, $routes, $context )['checks'];
		scorecard_assert( $status === $checks['design_scale']['status'] && array( 'palette_count' => $colors, 'font_size_count' => $sizes, 'formula_name_count' => $formula_names ) === $checks['design_scale']['measured'], $name . ': design scale ' . json_encode( $checks['design_scale'] ) );
		scorecard_assert( 'pass' === $checks['design_tokens']['status'], $name . ': preset use is a separate check' );
	}
	$report = Static_Site_Importer_Import_Report::from_array( array( 'materialization_receipt' => array( 'theme' => array( 'dir' => $scale_theme ), 'scorecard_context' => $context ) ) );
	Static_Site_Importer_Diagnostic_Projection::refresh_projections( $report, array(), false );
	scorecard_assert( array( 'design_scale' ) === $report['compact_summary']['block_theme_scorecard']['failing_checks'] && empty( $report['quality']['fail_import'] ) && empty( $report['import_validation_result']['fail_import'] ), 'A design scale past its limits is reported and never fails an import' );
	foreach ( array( 8192 => 'pass', 8193 => 'fail' ) as $bytes => $status ) {
		file_put_contents( $scale_theme . '/functions.php', str_pad( '<?php ', $bytes, '/' ) );
		$assets = Static_Site_Importer_Block_Theme_Scorecard::measure( $scale_theme, $routes, $context )['checks']['proportionate_assets'];
		scorecard_assert( $status === $assets['status'] && $bytes === $assets['measured']['functions_php_bytes'], 'functions.php limit at ' . $bytes . ' bytes: ' . json_encode( $assets ) );
	}
	// A renamed engine class is still an engine class: the plan's rename map
	// decides, so an authored class sharing the namespace stays clean.
	$renamed_theme = $root . '/renamed'; mkdir( $renamed_theme . '/templates', 0777, true ); mkdir( $renamed_theme . '/parts' );
	foreach ( array( 'theme.json', 'style.css', 'screenshot.png', 'templates/index.html', 'parts/header.html', 'parts/footer.html' ) as $file ) { copy( $root . '/good/' . $file, $renamed_theme . '/' . $file ); }
	file_put_contents( $renamed_theme . '/parts/footer.html', '<!-- wp:paragraph {"className":"eyebrow good-hero good-paragraph-m"} --><p class="eyebrow good-hero good-paragraph-m">Footer</p><!-- /wp:paragraph -->' );
	$renamed_context = $context + array( 'published_engine_classes' => array( 'good-paragraph-m', 'good-unused' ) );
	$naming          = Static_Site_Importer_Block_Theme_Scorecard::measure( $renamed_theme, $routes, $renamed_context )['checks']['class_naming'];
	scorecard_assert( 'fail' === $naming['status'] && 1 === $naming['measured']['engine_class_tokens'] && 1 === $naming['measured']['renamed_engine_class_tokens'], 'Renamed engine classes are counted: ' . json_encode( $naming['measured'] ) );
	$naming = Static_Site_Importer_Block_Theme_Scorecard::measure( $renamed_theme, $routes, $context )['checks']['class_naming'];
	scorecard_assert( 'pass' === $naming['status'] && 0 === $naming['measured']['renamed_engine_class_tokens'], 'Theme-named classes the engine did not write pass' );
	// Production imports report the finding and still succeed.
	$report = Static_Site_Importer_Import_Report::from_array( array( 'materialization_receipt' => array( 'theme' => array( 'dir' => $renamed_theme ), 'scorecard_context' => $renamed_context ) ) );
	Static_Site_Importer_Diagnostic_Projection::refresh_projections( $report, array(), false );
	scorecard_assert( array( 'class_naming' ) === $report['compact_summary']['block_theme_scorecard']['failing_checks'] && 1 === $report['finding_packets']['count'], 'Renamed engine classes become one finding' );
	scorecard_assert( false === $report['block_theme_scorecard']['gating'] && empty( $report['quality']['fail_import'] ) && empty( $report['import_validation_result']['fail_import'] ), 'Class naming never fails an import' );
	// A part that is no header or footer is duplicated only where the route's own
	// template renders it too; a header in page content is, on any route.
	$shared_theme = $root . '/shared'; mkdir( $shared_theme . '/templates', 0777, true ); mkdir( $shared_theme . '/parts' );
	foreach ( array( 'theme.json', 'style.css', 'screenshot.png', 'functions.php', 'templates/index.html', 'templates/page.html', 'parts/header.html', 'parts/footer.html' ) as $file ) { copy( $root . '/good/' . $file, $shared_theme . '/' . $file ); }
	$byline = '<!-- wp:paragraph --><p>Shared byline</p><!-- /wp:paragraph -->';
	file_put_contents( $shared_theme . '/parts/chrome-1.html', $byline );
	file_put_contents( $shared_theme . '/templates/single-post.html', $template . '<!-- wp:template-part {"slug":"chrome-1"} /-->' );
	$shared_routes = array(
		array( 'route' => '/about', 'post_type' => 'page', 'post_content' => $byline ),
		array( 'route' => '/contact', 'post_type' => 'page', 'post_content' => $byline . $header ),
		array( 'route' => '/news', 'post_type' => 'post', 'post_content' => $byline ),
	);
	$duplicated = Static_Site_Importer_Block_Theme_Scorecard::measure( $shared_theme, $shared_routes, $context )['checks']['shared_shell']['measured']['duplicated_parts_by_route'];
	scorecard_assert( array( '/contact' => array( 'header' ), '/news' => array( 'chrome-1' ) ) === $duplicated, 'Only parts the route renders, and headers and footers, are duplicated: ' . json_encode( $duplicated ) );
	// An empty box or a zero-width character shows nothing, so a page that has one
	// too repeats no chrome. A part with an image or a server-rendered block does.
	$shown = array(
		'<!-- wp:group {"className":"spacer"} --><div class="wp-block-group spacer"></div><!-- /wp:group -->' => false,
		"<!-- wp:paragraph --><p><mark>\u{200B}</mark></p><!-- /wp:paragraph -->" => false,
		'<!-- wp:group --><div class="wp-block-group"><!-- wp:image --><figure class="wp-block-image"><img src="a.png" alt=""/></figure><!-- /wp:image --></div><!-- /wp:group -->' => true,
		'<!-- wp:group --><div class="wp-block-group"><!-- wp:site-title /--></div><!-- /wp:group -->' => true,
	);
	foreach ( $shown as $part => $counts ) {
		file_put_contents( $shared_theme . '/parts/chrome-1.html', $part );
		$measured = Static_Site_Importer_Block_Theme_Scorecard::measure( $shared_theme, array( array( 'route' => '/news', 'post_type' => 'post', 'post_content' => $part ) ), $context )['checks']['shared_shell']['measured']['duplicated_parts_by_route'];
		scorecard_assert( ( $counts ? array( '/news' => array( 'chrome-1' ) ) : array() ) === $measured, 'Only a part that shows something is duplicated: ' . $part . json_encode( $measured ) );
	}
	file_put_contents( $root . '/bad/parts/footer-unused.html', $footer );
	$repeated = '<!-- wp:group --><div><!-- wp:paragraph --><p>Sidebar</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
	for ( $i = 1; $i <= 3; ++$i ) { file_put_contents( $root . '/bad/templates/page-' . $i . '.html', $template . $repeated . '<!-- wp:heading {"anchor":"id-' . $i . '"} --><h2>Page ' . $i . '</h2><!-- /wp:heading -->' ); }
	$routes[0]['post_content'] .= $header;
	$bad = Static_Site_Importer_Block_Theme_Scorecard::measure( $root . '/bad', $routes, $context );
	scorecard_assert( 'fail' === $bad['checks']['shared_shell']['status'], 'Bad shell fails' );
	scorecard_assert( array( 'footer-unused' ) === $bad['checks']['shared_shell']['measured']['unreferenced_parts'], 'Unused part' );
	scorecard_assert( array( 'header' ) === $bad['checks']['shared_shell']['measured']['duplicated_parts_by_route']['/'], 'Duplicated header' );
	$economy = $bad['checks']['template_economy'];
	scorecard_assert( 'fail' === $economy['status'] && 3 === $economy['measured']['custom_template_count'] && 1 === $economy['measured']['distinct_custom_template_structures'] && 2 === $economy['measured']['distinct_template_structures'], 'Template structure ignores text and IDs' );
	scorecard_assert( 2 * strlen( $repeated ) === $economy['measured']['repeated_block_markup_bytes'], 'Repeated bytes exclude nested double counting' );
	// A frame around the post content, a reference and a bare dynamic block
	// have no shorter shared form. A section copied into two templates does,
	// also when it sits inside that frame.
	$section = '<!-- wp:group {"className":"offer"} --><div class="wp-block-group offer"><!-- wp:heading --><h2 class="wp-block-heading">Visit us</h2><!-- /wp:heading --><!-- wp:paragraph --><p>Open every day.</p><!-- /wp:paragraph --><!-- wp:image --><figure class="wp-block-image"><img src="/a.jpg" alt=""/></figure><!-- /wp:image --><!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/book">Book</a></div><!-- /wp:button --></div><!-- /wp:buttons --></div><!-- /wp:group -->';
	foreach ( array( 'frame-only' => '', 'frame-with-section' => $section ) as $name => $copied ) {
		$dir = $root . '/' . $name; mkdir( $dir . '/templates', 0777, true );
		foreach ( array( 'page', 'single' ) as $slug ) {
			file_put_contents( $dir . '/templates/' . $slug . '.html', '<!-- wp:group {"tagName":"main","layout":{"type":"constrained"}} --><main class="wp-block-group">' . $template . $copied . '</main><!-- /wp:group --><!-- wp:pattern {"slug":"theme/more-posts"} /--><!-- wp:post-date /-->' );
		}
		$economy = Static_Site_Importer_Block_Theme_Scorecard::measure( $dir, $routes, $context )['checks']['template_economy'];
		scorecard_assert( strlen( $copied ) === $economy['measured']['repeated_block_markup_bytes'] && ( '' === $copied ? 'pass' : 'fail' ) === $economy['status'], $name . ': only the copied section counts as repeated: ' . json_encode( $economy ) );
	}
	// Nor does a copied box that shows nothing: there is nothing to edit in it.
	foreach ( $shown as $box => $counts ) {
		$dir = $root . '/copied-box-' . md5( $box ); mkdir( $dir . '/templates', 0777, true );
		foreach ( array( 'page', 'single' ) as $slug ) { file_put_contents( $dir . '/templates/' . $slug . '.html', $template . $box ); }
		$measured = Static_Site_Importer_Block_Theme_Scorecard::measure( $dir, $routes, $context )['checks']['template_economy']['measured']['repeated_block_markup_bytes'];
		scorecard_assert( ( $counts ? strlen( $box ) : 0 ) === $measured, 'Only a copied box that shows something counts as repeated: ' . $box . $measured );
	}
	// The default template and a more specific one must each show the current
	// item, so its fields are no repeated design work. Anything saved still is.
	$economy_table = require __DIR__ . '/fixtures/template-economy-cases.php';
	foreach ( $economy_table['cases'] as $name => list( $templates, $counted ) ) {
		$economy  = $economy_table['measure']( $root . '/economy-' . md5( $name ), $templates );
		$expected = $economy_table['bytes']( $counted );
		scorecard_assert( $expected === $economy['measured']['repeated_block_markup_bytes'], $name . ': expected ' . $expected . ', got ' . json_encode( $economy ) );
	}
	$report = Static_Site_Importer_Import_Report::from_array( array( 'materialization_receipt' => array( 'theme' => array( 'dir' => $root . '/good' ), 'scorecard_context' => $context ) ) );
	Static_Site_Importer_Diagnostic_Projection::refresh_projections( $report, array(), false );
	scorecard_assert( 'pass' === $report['block_theme_scorecard']['checks']['shared_shell']['status'], 'Projection measures theme' );
	scorecard_assert( str_contains( $report['owner_handoff_evidence']['report_card'], '| template_economy | pass |' ), 'Report card table' );
	scorecard_assert( false === $report['block_theme_scorecard']['gating'] && empty( $report['quality']['fail_import'] ), 'Signals do not change gate' );
	scorecard_assert( 0 === $report['finding_packets']['count'] && array() === $report['compact_summary']['block_theme_scorecard']['failing_checks'], 'A passing theme reports no scorecard findings' );
	$report = Static_Site_Importer_Import_Report::from_array( array( 'materialization_receipt' => array( 'theme' => array( 'dir' => $root . '/bad' ), 'scorecard_context' => $context ) ) );
	Static_Site_Importer_Diagnostic_Projection::refresh_projections( $report, array(), false );
	$failing = $report['compact_summary']['block_theme_scorecard']['failing_checks'];
	$packets = array_column( $report['finding_packets']['packets'], null, 'id' );
	scorecard_assert( array( 'shared_shell', 'template_economy' ) === $failing && 'reported' === $report['finding_packets']['status'] && count( $failing ) === count( $packets ), 'Each failing check is summarized and becomes one finding' );
	$economy_packet = $packets['finding-block-theme-scorecard-template_economy'];
	scorecard_assert( 'blocks-engine/php-transformer' === $economy_packet['owner'] && 'warning' === $economy_packet['severity'] && 'acceptable_conversion' === $economy_packet['acceptability'], 'Finding is a routed, acceptable-conversion warning' );
	scorecard_assert( $bad['checks']['template_economy']['measured'] === $economy_packet['observed']['measured'] && array( 'custom_templates_max' => 1, 'repeated_block_markup_bytes_max' => 0 ) === $economy_packet['expected']['pass_threshold'], 'Finding carries measured value and threshold' );
	scorecard_assert( empty( $report['quality']['fail_import'] ) && 0 === $report['compact_summary']['diagnostic_count'], 'Scorecard findings stay out of the gate and diagnostic counts' );
	$report = Static_Site_Importer_Import_Report::from_array( array() );
	Static_Site_Importer_Diagnostic_Projection::refresh_projections( $report, array(), false );
	scorecard_assert( isset( $report['block_theme_scorecard'] ), 'Every report has scorecard, even before materialization' );
	echo "Block theme scorecard smoke passed\n";
} finally {
	if ( is_dir( $root ) ) { $iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ); foreach ( $iterator as $file ) { $file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() ); } rmdir( $root ); }
}
