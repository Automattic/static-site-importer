<?php
/**
 * A header or footer the capture saw unrendered at rest is page content, not a
 * page-owned site shell landmark.
 *
 * The reduced page has a visible site header and footer, a hidden app view
 * (`display: none` at rest) with its own top bar, a header hidden only on
 * narrow screens, and a hidden copy of the site header. The capture's box
 * tree records each element's `display` per viewport. The scorecard's
 * `shared_shell` check must skip only the app view's header: a landmark
 * rendered in any viewport, a visible leftover header, or a hidden copy of
 * the shell header part still fails it.
 *
 * The same evidence covers buttons: the `theme_json` check expects no button
 * style for a page whose only button the capture saw unrendered, and still
 * fails for a rendered one.
 *
 * Run from the repository root:
 * php tests/smoke-unrendered-landmarks.php
 *
 * @package StaticSiteImporter
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
function apply_filters( $hook, $value, ...$args ) { return $value; }
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
function get_post( $id ) { return $GLOBALS['unrendered_posts'][ $id ] ?? null; }
function get_posts( $args ) { return array(); }

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( require __DIR__ . '/fixtures/wordpress-core-root.php' );
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-content-policy.php';
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-block-theme-scorecard.php';

$failures = array();
$check    = static function ( bool $ok, string $message ) use ( &$failures ): void {
	if ( ! $ok ) {
		$failures[] = $message;
	}
};

// The capture's box tree: each node's used `display` in both viewports.
$html     = (string) file_get_contents( __DIR__ . '/fixtures/unrendered-landmarks/website/index.html' );
$display  = array_fill_keys( array_map( static fn( int $n ): string => 'n' . $n, range( 0, 20 ) ), array( 'desktop' => 'block', 'mobile' => 'block' ) );
$display['n9']  = array( 'desktop' => 'none', 'mobile' => 'none' );
$display['n15'] = array( 'desktop' => 'block', 'mobile' => 'none' );
$display['n18'] = array( 'desktop' => 'none', 'mobile' => 'none' );
$box_tree = static function ( string $hash ) use ( $display ): string {
	$nodes = array();
	foreach ( $display as $id => $viewports ) {
		foreach ( $viewports as $viewport => $value ) {
			$nodes[ $id ]['viewports'][ $viewport ]['used_styles']['display'] = $value;
		}
	}
	return (string) json_encode(
		array(
			'schema'      => 'blocks-engine/box-tree/v2',
			'source_path' => 'website/index.html',
			'source_hash' => $hash,
			'viewports'   => array(
				'desktop' => array( 'width' => 1440, 'height' => 900 ),
				'mobile'  => array( 'width' => 390, 'height' => 844 ),
			),
			'nodes'       => $nodes,
		)
	);
};
$artifact = static fn( string $tree ): array => array(
	'files' => array(
		array( 'path' => 'website/index.html', 'content' => $html ),
		array( 'path' => 'website/box-tree/index.json', 'content' => $tree ),
	),
);

$evidence = Static_Site_Importer_Unrendered_Landmarks::from_artifact( $artifact( $box_tree( hash( 'sha256', $html ) ) ) );
$found    = array_map( static fn( array $landmark ): string => $landmark['area'] . ':' . $landmark['node_id'], $evidence['website/index.html'] ?? array() );
$check( array( 'header:n10', 'header:n19', 'button:n12' ) === $found, 'Only headers and buttons unrendered in every viewport are evidence: ' . json_encode( $evidence ) );
$check( Static_Site_Importer_Unrendered_Landmarks::text_fingerprint( 'DashboardSign out' ) === ( $evidence['website/index.html'][0]['text_fingerprint'] ?? null ), 'Script text is not part of the fingerprint' );
$check( array() === Static_Site_Importer_Unrendered_Landmarks::from_artifact( $artifact( $box_tree( hash( 'sha256', 'other bytes' ) ) ) ), 'A box tree bound to other bytes is no evidence' );

// Score the imported page through the public report path.
$dir = sys_get_temp_dir() . '/ssi-unrendered-landmarks-' . bin2hex( random_bytes( 6 ) );
mkdir( $dir . '/templates', 0777, true );
mkdir( $dir . '/parts' );
$shell = '<!-- wp:template-part {"slug":"header","area":"header"} /--><!-- wp:post-content /--><!-- wp:template-part {"slug":"footer","area":"footer"} /-->';
file_put_contents( $dir . '/templates/index.html', $shell );
file_put_contents( $dir . '/templates/page.html', $shell );
$site_nav = '<!-- wp:paragraph --><p><a href="/">Home</a> <a href="/about/">About</a></p><!-- /wp:paragraph -->';
file_put_contents( $dir . '/parts/header.html', '<!-- wp:group {"tagName":"header"} --><header class="wp-block-group">' . $site_nav . '</header><!-- /wp:group -->' );
file_put_contents( $dir . '/parts/footer.html', '<!-- wp:paragraph --><p>Footer</p><!-- /wp:paragraph -->' );

$group     = static fn( string $tag, string $inner ): string => '<!-- wp:group {"tagName":"' . $tag . '"} --><' . $tag . ' class="wp-block-group">' . $inner . '</' . $tag . '><!-- /wp:group -->';
$paragraph = static fn( string $text ): string => '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
$welcome   = '<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">Welcome</h1><!-- /wp:heading -->';
$app_view  = $group( 'div', $group( 'header', $paragraph( 'Dashboard' ) . '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><button type="button" class="wp-block-button__link wp-element-button">Sign out</button></div><!-- /wp:button --></div><!-- /wp:buttons -->' ) . $group( 'div', $paragraph( 'Reports' ) ) );
$score     = static function ( string $content ) use ( $dir, $evidence ): array {
	$GLOBALS['unrendered_posts'][1] = (object) array( 'post_type' => 'page', 'post_name' => 'home', 'post_content' => $content );
	$report = array(
		'source_of_truth'         => array( 'desired' => array( 'pages' => array( array( 'route' => 'website/index.html', 'post_type' => 'page', 'slug' => 'home' ) ) ) ),
		'materialization_receipt' => array(
			'theme'             => array( 'dir' => $dir ),
			'wordpress'         => array( array( 'id' => 1, 'source_path' => 'website/index.html' ) ),
			'scorecard_context' => array( 'unrendered_landmarks' => $evidence ),
		),
	);
	return Static_Site_Importer_Block_Theme_Scorecard::from_import( $report )['checks'];
};

$cases = array(
	'the hidden app view header is page content'      => array( $welcome . $app_view, 'pass', array() ),
	'a visible leftover header still counts'          => array( $group( 'header', $paragraph( 'Announcements' ) ) . $welcome . $app_view, 'fail', array( 'website/index.html' => array( 'header' ) ) ),
	'a header rendered on wide screens still counts'  => array( $welcome . $group( 'div', $group( 'header', $paragraph( 'Wide banner' ) ) ), 'fail', array( 'website/index.html' => array( 'header' ) ) ),
	'a hidden copy of the shell header still counts'  => array( $welcome . $group( 'div', $group( 'header', $site_nav ) ), 'fail', array( 'website/index.html' => array( 'header' ) ) ),
);
foreach ( $cases as $name => list( $content, $status, $landmarks ) ) {
	$shared = $score( $content )['shared_shell'];
	$check( $status === $shared['status'] && $landmarks === $shared['measured']['page_shell_landmarks'], ucfirst( $name ) . ': ' . json_encode( $shared['measured'] ) );
}
$check( array( 'website/index.html' => array( 'header' ) ) === $score( $welcome . $app_view )['shared_shell']['measured']['unrendered_page_landmarks'], 'The skipped landmark is reported' );

// The theme styles no button. Only a rendered one needs a style.
file_put_contents( $dir . '/theme.json', json_encode( array( 'version' => 3, 'settings' => array( 'appearanceTools' => true ), 'styles' => array( 'elements' => array( 'link' => array( 'color' => array( 'text' => '#000' ) ), 'h1' => array( 'color' => array( 'text' => '#000' ) ) ) ) ) ) );
$button = static fn( string $label ): string => '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/">' . $label . '</a></div><!-- /wp:button --></div><!-- /wp:buttons -->';
foreach ( array(
	'an unrendered button needs no style' => array( $button( 'Sign out' ), 'pass', false, array( 'website/index.html' => 1 ) ),
	'a rendered button needs a style'     => array( $button( 'Sign up' ), 'fail', true, array() ),
	'a rendered button beside it counts'  => array( $button( 'Sign out' ) . $button( 'Sign up' ), 'fail', true, array( 'website/index.html' => 1 ) ),
) as $name => list( $content, $status, $used, $skipped ) ) {
	$styles = $score( $welcome . $content )['theme_json'];
	$check( $status === $styles['status'] && $used === $styles['measured']['elements']['button']['used'] && $skipped === ( $styles['measured']['unrendered_buttons'] ?? null ), ucfirst( $name ) . ': ' . json_encode( $styles['measured'] ) );
}

// A button in a template part is judged by every route that renders the part.
$hidden_on  = array( array( 'area' => 'button', 'text_fingerprint' => Static_Site_Importer_Unrendered_Landmarks::text_fingerprint( 'Home' ) ) );
$part_score = static function ( array $templates, array $routes ) use ( $dir, $button, $welcome ): array {
	$theme = $dir . '/part-theme';
	mkdir( $theme . '/templates', 0777, true );
	mkdir( $theme . '/parts' );
	copy( $dir . '/theme.json', $theme . '/theme.json' );
	file_put_contents( $theme . '/parts/entry-end.html', '<!-- wp:template-part {"slug":"pager"} /-->' );
	file_put_contents( $theme . '/parts/pager.html', $button( 'Home' ) );
	foreach ( $templates as $slug => $markup ) {
		file_put_contents( $theme . '/templates/' . $slug . '.html', '<!-- wp:post-content /-->' . $markup );
	}
	foreach ( $routes as $slug => $landmarks ) {
		$routes[ $slug ] = array( 'route' => $slug, 'post_type' => 'page', 'slug' => $slug, 'post_content' => $welcome, 'unrendered_landmarks' => $landmarks );
	}
	$measured = Static_Site_Importer_Block_Theme_Scorecard::measure( $theme, $routes, array() )['checks']['theme_json'];
	array_map( 'unlink', array_merge( glob( $theme . '/*/*.html' ), array( $theme . '/theme.json' ) ) );
	array_map( 'rmdir', array( $theme . '/templates', $theme . '/parts', $theme ) );
	return $measured;
};
$place = '<!-- wp:template-part {"slug":"entry-end"} /-->';
foreach ( array(
	'hidden on every route'                   => array( array( 'page' => $place ), array( 'one' => $hidden_on, 'two' => $hidden_on ), array( 'parts/pager' => 1 ) ),
	'rendered on one route'                   => array( array( 'page' => $place ), array( 'one' => $hidden_on, 'two' => array() ), array() ),
	'rendered through another template'       => array( array( 'page' => $place, 'page-two' => $place ), array( 'one' => $hidden_on, 'two' => array() ), array() ),
	'rendered on a route without the part'    => array( array( 'page' => $place, 'page-two' => '' ), array( 'one' => $hidden_on, 'two' => array() ), array( 'parts/pager' => 1 ) ),
	'in a template no measured route renders' => array( array( 'page' => $place, '404' => $place ), array( 'one' => $hidden_on ), array() ),
	'in the template itself'                  => array( array( 'page' => $button( 'Home' ) . $place ), array( 'one' => $hidden_on ), array( 'templates/page' => 1, 'parts/pager' => 1 ) ),
) as $name => list( $templates, $routes, $skipped ) ) {
	$styles = $part_score( $templates, $routes );
	$check( ( $skipped ? 'pass' : 'fail' ) === $styles['status'] && (bool) $skipped !== $styles['measured']['elements']['button']['used'] && $skipped === $styles['measured']['unrendered_buttons'], 'A template button ' . $name . ': ' . json_encode( $styles['measured'] ) );
}

// A label a rendered link shares cannot name the unrendered button.
$shared_label = str_replace( '<h1 data-blocks-engine-node-id="n6">Welcome</h1>', '<h1 data-blocks-engine-node-id="n6">Welcome</h1><a href="/out/">Sign out</a>', $html );
$ambiguous    = $artifact( $box_tree( hash( 'sha256', $shared_label ) ) );
$ambiguous['files'][0]['content'] = $shared_label;
$check( array( 'header', 'header' ) === array_column( Static_Site_Importer_Unrendered_Landmarks::from_artifact( $ambiguous )['website/index.html'] ?? array(), 'area' ), 'A label a rendered link shares is no evidence' );

// A page the capture stored no box tree for: its own stylesheets must prove
// that nothing can show the button.
$css_page = static function ( string $css, string $body = '<a class="home-link" href="/">Home</a>', ?string $linked = null ): array {
	$files = array( array( 'path' => 'website/about/index.html', 'content' => '<!DOCTYPE html><html><head>' . ( null === $linked ? '' : '<link rel="stylesheet" href="/site.css">' ) . '<style>' . $css . '</style></head><body><main><h1>About</h1>' . $body . '</main></body></html>' ) );
	if ( $linked ) {
		$files[] = array( 'path' => 'website/site.css', 'content' => $linked );
	}
	return array_column( Static_Site_Importer_Unrendered_Landmarks::from_artifact( array( 'files' => $files ) )['website/about/index.html'] ?? array(), 'area' );
};
$hide = '.home-link{display:none!important}';
foreach ( array(
	'an unconditional important rule hides it'   => array( array( 'button' ), array( $hide ) ),
	'a linked stylesheet hides it'               => array( array( 'button' ), array( '', '<a class="home-link" href="/">Home</a>', $hide ) ),
	'a hidden ancestor hides it'                 => array( array( 'button' ), array( '.pager{display:none!important}', '<div class="pager"><a href="/">Home</a></div>' ) ),
	'an unrelated important display is no doubt' => array( array( 'button' ), array( $hide . '.menu{display:flex!important}' ) ),
	'an ordinary rule may be overridden'         => array( array(), array( '.home-link{display:none}' ) ),
	'one width is not every width'               => array( array(), array( '@media (max-width:600px){' . $hide . '}' ) ),
	'a narrow rule shows it again'               => array( array(), array( $hide . '@media (max-width:600px){a.home-link{display:block!important}}' ) ),
	'a state shows it again'                     => array( array(), array( $hide . 'main:hover .home-link{display:block!important}' ) ),
	'an inline style shows it again'             => array( array(), array( $hide, '<a class="home-link" style="display:block!important" href="/">Home</a>' ) ),
	'a visible link shares its label'            => array( array(), array( $hide, '<a class="home-link" href="/">Home</a><a href="/">Home</a>' ) ),
	'a stylesheet is missing'                    => array( array(), array( $hide, '<a class="home-link" href="/">Home</a>', '' ) ),
) as $name => list( $expected, $arguments ) ) {
	$check( $expected === $css_page( ...$arguments ), 'Stylesheet evidence: ' . $name );
}

array_map( 'unlink', array_merge( glob( $dir . '/*/*.html' ), glob( $dir . '/theme.json' ) ) );
rmdir( $dir . '/templates' );
rmdir( $dir . '/parts' );
rmdir( $dir );

if ( $failures ) {
	fwrite( STDERR, "FAIL\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}
echo "PASS unrendered landmarks\n";
