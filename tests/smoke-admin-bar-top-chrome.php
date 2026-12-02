<?php
/**
 * Frontend top chrome offsets across canonical carried stylesheets.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/fixtures/core-html-api.php';
define( 'ABSPATH', __DIR__ . '/' );
require_once dirname( __DIR__ ) . '/includes/class-static-site-importer-site-plan-preparation.php';

$plan = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint' => 'index.html',
		'files'      => array(
			'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><header class="masthead"><p>Brand</p></header><main class="page page-template-default"><div class="fixed top-0"><p>Toolbar</p></div><div class="absolute top-0"><p>Badge</p></div><a class="widget-link" href="#">Widget</a></main></body></html>', // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Source HTML fixture for artifact compilation.
			'site.css'   => '.masthead{position:fixed;top:2rem!important}.fixed{position:fixed}.top-0{top:0}.absolute{position:absolute}.dock :where(.dock-item,.widget-link,.dock-icon){position:fixed}.slider :where(.slide-arrow,.widget-link,.slide-dot){top:50%}.page{max-width:55rem}.page-template-default{padding:10px}@media (min-width:900px){.masthead{position:fixed;top:10px}}',
		),
	)
)->toArray()['source_reports']['wordpress_site_plan'];

$css = '';
foreach ( $plan['writes'] as $write ) {
	if ( str_ends_with( $write['target_path'], '.css' ) ) {
		$css .= $write['payload']['data'] . "\n";
	}
}

// Test the engine output before SSI adds its split-utility and mobile fallback.
$checks = array(
	'engine offsets a fixed header' => str_contains( $css, 'body.admin-bar .masthead{top:calc((2rem) + var(--wp-admin--admin-bar--height,32px))!important}' ),
	'engine preserves media scope'  => str_contains( $css, '@media (min-width:900px){body.admin-bar .masthead{top:calc((10px) + var(--wp-admin--admin-bar--height,32px))!important}}' ),
);

$wrapper_declarations = array(
	'page'                  => 'max-width:55rem',
	'page-template-default' => 'padding:10px',
);
foreach ( $wrapper_declarations as $class => $declaration ) {
	$marker = 'blocks-engine-source-class-' . substr( hash( 'sha256', $class ), 0, 12 ) . '-0';

	$checks[ "engine scopes .$class to its source marker" ] = str_contains( $css, '.' . $marker . '{' . $declaration . '}' )
		&& ! str_contains( $css, '.' . $class . '{' . $declaration . '}' )
		&& str_contains( $plan['pages'][0]['canonical_block_markup'], $marker );
}

$resolved = array(
	'pages'  => array( array( 'resolved_block_markup' => $plan['pages'][0]['canonical_block_markup'] ) ),
	'writes' => $plan['writes'],
);
$writes   = array_column( Static_Site_Importer_Site_Plan_Preparation::with_admin_bar_top_chrome( $resolved )['writes'], null, 'target_path' );
$style    = $writes['style.css']['payload']['data'];

$checks['SSI bridges split utilities']           = str_contains( $style, ':root .fixed.top-0 { top: calc(0px + var(--wp-admin--admin-bar--height, 0px)); }' );
$checks['SSI resets the split offset on mobile'] = str_contains( $style, '@media screen and (max-width: 600px) { :root .fixed.top-0 { top: 0; } }' );
$checks['SSI keeps the authored mobile top']     = str_contains( $style, '@media screen and (max-width: 600px) { :root .masthead { top: 2rem!important; } }' );
$checks['SSI does not offset absolute elements'] = ! str_contains( $style, '.absolute.top-0' );
$checks['SSI keeps selector arguments together'] = ! str_contains( $style, 'widget-link' );
$checks['SSI updates the scaffold payload hash'] = hash( 'sha256', $style ) === $writes['style.css']['payload_hash'];

foreach ( $checks as $label => $passed ) {
	if ( ! $passed ) {
		fwrite( STDERR, "FAIL: $label\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone smoke reports to stderr.
	}
}
if ( in_array( false, $checks, true ) ) {
	exit( 1 );
}
echo "Admin-bar top chrome passed.\n";
