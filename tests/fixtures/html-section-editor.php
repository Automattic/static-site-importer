<?php
/**
 * Seed the HTML section acceptance fixture from real destination runtime and stylesheet writes.
 * Run with wp eval-file on a disposable WordPress 7.1+ install without SSI active.
 *
 * @package StaticSiteImporter
 */

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-static-site-importer-generated-runtime-package.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-static-site-importer-stylesheet-materializer.php';

$markup = <<<'HTML'
<!-- wp:html -->
<section class="ssi-edit-fixture">
<h2>First <i class="star"></i> second &amp; third</h2>
<h1>Made to be<br><em>carried.</em></h1>
<h3>Before<em>inline</em></h3>
<div class="loose">Loose &copy; text</div>
<a class="cta" href="/original">Explore the collection</a>
<img class="hero" src='/old.svg' srcset="/old.svg 1x" sizes="100px" width="100" height="50" alt="Old">
<a class="picture-link" href="/picture"><picture><source srcset="/old.svg 1x" media="(min-width: 100px)"><img src="/old.svg" alt="Picture" width="100" height="50"></picture></a>
<b class="tag">New</b>
<a class="social" aria-label="Social" href="/social"><svg width="24" height="24" viewBox="0 0 24 24"><circle cx="12" cy="12" r="8" /></svg></a>
<svg aria-label="Drawing" width="32" height="24" viewBox="0 0 32 24"><path d="M0 24L16 0L32 24Z" /></svg>
<!-- wp:heading -->
<h2 class="wp-block-heading">Native heading</h2>
<!-- /wp:heading -->
</section>
<!-- /wp:html -->

<!-- wp:html -->
<section class="closed"><iframe title="Embedded fixture" srcdoc="&lt;p&gt;Frame&lt;/p&gt;" width="80" height="36">a < b</iframe><style>.closed span::after { content: "<i>"; }</style><script type="application/json">{"raw":"<em>"}</script><span class="after-leaves">After closed leaves</span><table><tr><td>Ambiguous table text</td></tr></table></section>
<!-- /wp:html -->

<!-- wp:paragraph -->
<p>Another block</p>
<!-- /wp:paragraph -->

<!-- wp:html -->
<div class="outer-html">
<!-- wp:html -->
<section class="nested-html">
<h2>Nested title</h2>
<a href="/nested">Nested link</a>
<button type="button">Two words</button>
<span aria-hidden="true">01 / 03</span>
<img src="/old.svg" alt="Nested image" width="40" height="24">
</section>
<!-- /wp:html -->
</div>
<!-- /wp:html -->
HTML;
$payload = array(
	'schema'           => Static_Site_Importer_Companion_Plugin::PAYLOAD_SCHEMA,
	'site_slug'        => 'ssi-html-fixture',
	'site_name'        => 'SSI HTML Fixture',
	'blocks'           => array(),
	'runtime_features' => array(),
);
$declare = static fn ( string $content, array $page = array() ): array => Static_Site_Importer_Generated_Runtime_Package::with_html_section_editor(
	$payload,
	array( 'pages' => array( array( 'materialized_block_markup' => $content ) + $page ) )
);
$feature_payload = $declare( $markup );
$asset           = 'ssi-runtime/editor/ssi-html-sections.js';
$canvas_style    = 'ssi-runtime/editor/html-section-canvas.css';
$package         = Static_Site_Importer_Generated_Runtime_Package::theme( $feature_payload );
$plugin          = Static_Site_Importer_Companion_Plugin::scaffold( $feature_payload );
if ( is_wp_error( $plugin ) ) {
	WP_CLI::error( $plugin->get_error_message() );
}
$plugin_assets = array( $plugin['slug'] . '/editor/ssi-html-sections.js', $plugin['slug'] . '/editor/html-section-canvas.css' );
foreach ( array( '<!-- wp:paragraph --><p>Native</p><!-- /wp:paragraph -->', '<!-- wp:html --><style>p{color:red}</style><!-- note --><div>&nbsp;</div><!-- /wp:html -->' ) as $negative ) {
	$without = Static_Site_Importer_Generated_Runtime_Package::theme( $declare( $negative ) );
	$plain   = Static_Site_Importer_Companion_Plugin::scaffold( $declare( $negative ) + array( 'post_source_routes' => true ) );
	if ( isset( $without['files'][ $asset ] ) || isset( $without['files'][ $canvas_style ] ) || array_intersect( array_keys( $plain['files'] ), $plugin_assets ) ) {
		WP_CLI::error( 'HTML editor shipped without visible raw HTML.' );
	}
}
if ( ! empty( $declare( $markup, array( 'skip_materialization' => true ) )['runtime_features'] ) || ! isset( $package['files'][ $asset ], $package['files'][ $canvas_style ] ) || array_diff( $plugin_assets, array_keys( $plugin['files'] ) ) ) {
	WP_CLI::error( 'HTML editor packaging did not follow document content and owner.' );
}
$theme = get_theme_root() . '/ssi-html-fixture';
$css = <<<'CSS'
body { margin: 0; font: 16px/1.4 sans-serif; }
.ssi-edit-fixture { box-sizing: border-box; display: grid; grid-template-columns: 1fr 2fr; gap: 8px; margin: 0 4vw; padding: 24px; background: #eef; transform: skewX(-1deg); }
.ssi-edit-fixture > *, .ssi-edit-fixture .wp-block-heading { margin: 0; }
.ssi-edit-fixture .cta { display: inline-block; padding: 8px; background: #254; color: #fff; transform: skew(-7deg); }
.ssi-edit-fixture svg { fill: #254; }
.ssi-edit-fixture .star { display: inline-block; width: 12px; height: 12px; background: #254; clip-path: polygon(50% 0%, 62% 35%, 100% 38%, 72% 63%, 80% 100%, 50% 80%, 20% 100%, 28% 63%, 0% 38%, 38% 35%); }
.ssi-edit-fixture :is(h1, .cta):focus { outline: 12px solid white; }
img[src='/old.svg'] { background: #ada; }
@media(max-width: 600px) { .ssi-edit-fixture { grid-template-columns: 1fr; padding: 12px; } .ssi-edit-fixture h1 br { display: none; } }
CSS;
$files = Static_Site_Importer_Stylesheet_Materializer::stylesheet_writes( $theme, 'SSI HTML Fixture', $css, array(), array() );
$files[ $theme . '/assets/css/editor-style.css' ] .= "\n" . ThemeBootstrap::EDITOR_LINK_INTERACTION_CSS . "\n.wp-block-html{max-width:640px;margin:1em auto}";
foreach ( $package['files'] as $path => $bytes ) {
	$files[ $theme . '/' . $path ] = $bytes;
}
$files[ $theme . '/functions.php' ] = <<<'PHPFILE'
<?php
require_once get_theme_file_path( 'ssi-runtime/runtime.php' );
add_action( 'after_setup_theme', static function () { add_theme_support( 'editor-styles' ); add_editor_style( 'assets/css/editor-style.css' ); } );
add_action( 'wp_enqueue_scripts', static function () { wp_enqueue_style( 'ssi-fixture', get_stylesheet_uri() ); } );
PHPFILE;
$files[ $theme . '/templates/index.html' ] = '<!-- wp:post-content /-->';
$files[ $theme . '/theme.json' ] = '{"version":3,"settings":{"layout":{"contentSize":"640px","wideSize":"960px"}},"styles":{"spacing":{"blockGap":false}}}';
foreach ( $files as $path => $bytes ) {
	wp_mkdir_p( dirname( $path ) );
	file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable theme fixture.
}
switch_theme( 'ssi-html-fixture' );
wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ) )[0] );
$id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'HTML sections', 'post_content' => wp_slash( $markup ) ) );
$old_svg = '<svg xmlns="http://www.w3.org/2000/svg" width="100" height="50" viewBox="0 0 100 50"><rect width="100" height="50" fill="#b57"/><circle cx="50" cy="25" r="18" fill="#fff"/></svg>';
file_put_contents( ABSPATH . 'old.svg', $old_svg ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable site fixture.
$png = $theme . '/replacement.png';
$image = imagecreatetruecolor( 100, 50 );
imagefill( $image, 0, 0, imagecolorallocate( $image, 48, 111, 104 ) );
imagepng( $image, $png );
$attachment = media_handle_sideload( array( 'name' => 'ssi-replacement.png', 'tmp_name' => $png ), $id, 'SSI replacement' );
if ( is_wp_error( $attachment ) ) {
	WP_CLI::error( $attachment->get_error_message() );
}
update_post_meta( $attachment, '_wp_attachment_image_alt', 'Replacement' );
WP_CLI::line( wp_json_encode( array( 'id' => $id, 'markup' => get_post_field( 'post_content', $id, 'raw' ), 'image' => wp_get_attachment_url( $attachment ) ) ) );
