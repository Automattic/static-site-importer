<?php
/**
 * Blocks Engine delivers frontend top chrome offsets across linked stylesheets.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/fixtures/core-html-api.php';

$compiled = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'index.html',
		'files'      => array(
			'index.html'   => '<html><head><title>Top chrome</title><link rel="stylesheet" href="position.css"><link rel="stylesheet" href="insets.css"></head><body>'
				. '<header class="fixed top-0">Header</header><nav class="sticky top-gap">Navigation</nav>'
				. '<main><h1>Fixture</h1><p class="absolute top-0">Absolute</p><p class="top-unused">Unpaired inset</p>'
				. '<div class="masthead">Masthead</div><div class="navbar"><div class="topbar-row">Top bar</div></div>'
				. '<div class="dock"><a class="widget-link" href="#">Dock link</a></div>'
				. '<div class="slider"><a class="widget-link" href="#">Slider link</a></div></main></body></html>',
			'position.css' => '.fixed{position:fixed}.sticky{position:sticky}.absolute{position:absolute}.masthead{position:fixed;top:2rem!important}.dock :where(.dock-item,.widget-link,.dock-icon){position:fixed!important}.navbar :where(.topbar-row,.nav-row){position:fixed;top:0}',
			'insets.css'   => '.top-0{top:0}.top-gap{top:12px!important}.top-unused{top:4px}.slider :where(.slide-arrow,.widget-link,.slide-dot){top:50%}',
		),
	)
)->toArray();
$resolved = ( new WordPressSitePlanResolver() )->resolve( $compiled['source_reports']['wordpress_site_plan'], array( 'theme_uri' => 'https://example.test/theme' ) );
$css      = '';
foreach ( $resolved['writes'] as $write ) {
	if ( str_ends_with( $write['target_path'], '.css' ) && ! str_ends_with( $write['target_path'], '/editor-style.css' ) ) {
		$css .= "\n" . $write['payload']['data'];
	}
}

$checks = array(
	str_contains( $css, 'body.admin-bar .fixed.top-0{top:calc((0px) + var(--wp-admin--admin-bar--height,32px))!important}' ),
	str_contains( $css, 'body.admin-bar .sticky.top-gap{top:calc((12px) + var(--wp-admin--admin-bar--height,32px))!important}' ),
	str_contains( $css, 'body.admin-bar .masthead{top:calc((2rem) + var(--wp-admin--admin-bar--height,32px))!important}' ),
	str_contains( $css, '@media screen and (max-width:600px){body.admin-bar .fixed.top-0{top:0!important}}' ),
	str_contains( $css, '@media screen and (max-width:600px){body.admin-bar .sticky.top-gap{top:12px!important}}' ),
	str_contains( $css, '@media screen and (max-width:600px){body.admin-bar .masthead{top:2rem!important}}' ),
	str_contains( $css, 'body.admin-bar .navbar :where(.topbar-row,.nav-row){top:calc((0px) + var(--wp-admin--admin-bar--height,32px))!important}' ),
	str_contains( $css, '@media screen and (max-width:600px){body.admin-bar .navbar :where(.topbar-row,.nav-row){top:0!important}}' ),
	! str_contains( $css, 'body.admin-bar .absolute.top-0' ),
	! str_contains( $css, 'body.admin-bar .fixed.top-unused' ),
	// Classes inside :where() argument lists are not standalone utility selectors.
	str_contains( $css, '.dock :where(.dock-item,.widget-link,.dock-icon){position:fixed!important}' ),
	str_contains( $css, '.slider :where(.slide-arrow,.widget-link,.slide-dot){top:50%}' ),
	! str_contains( $css, 'body.admin-bar .widget-link' ),
);
if ( in_array( false, $checks, true ) ) {
	fwrite( STDERR, "Admin-bar top chrome regression\n" . $css );
	exit( 1 );
}
echo "Admin-bar top chrome passed.\n";
