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
$check( array( 'header:n10', 'header:n19' ) === $found, 'Only headers unrendered in every viewport are evidence: ' . json_encode( $evidence ) );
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
	return Static_Site_Importer_Block_Theme_Scorecard::from_import( $report )['checks']['shared_shell'];
};

$cases = array(
	'the hidden app view header is page content'      => array( $welcome . $app_view, 'pass', array() ),
	'a visible leftover header still counts'          => array( $group( 'header', $paragraph( 'Announcements' ) ) . $welcome . $app_view, 'fail', array( 'website/index.html' => array( 'header' ) ) ),
	'a header rendered on wide screens still counts'  => array( $welcome . $group( 'div', $group( 'header', $paragraph( 'Wide banner' ) ) ), 'fail', array( 'website/index.html' => array( 'header' ) ) ),
	'a hidden copy of the shell header still counts'  => array( $welcome . $group( 'div', $group( 'header', $site_nav ) ), 'fail', array( 'website/index.html' => array( 'header' ) ) ),
);
foreach ( $cases as $name => list( $content, $status, $landmarks ) ) {
	$shared = $score( $content );
	$check( $status === $shared['status'] && $landmarks === $shared['measured']['page_shell_landmarks'], ucfirst( $name ) . ': ' . json_encode( $shared['measured'] ) );
}
$check( array( 'website/index.html' => array( 'header' ) ) === $score( $welcome . $app_view )['measured']['unrendered_page_landmarks'], 'The skipped landmark is reported' );

array_map( 'unlink', array_merge( glob( $dir . '/*/*.html' ) ) );
rmdir( $dir . '/templates' );
rmdir( $dir . '/parts' );
rmdir( $dir );

if ( $failures ) {
	fwrite( STDERR, "FAIL\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}
echo "PASS unrendered landmarks\n";
