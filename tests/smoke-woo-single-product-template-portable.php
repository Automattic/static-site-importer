<?php
/**
 * A store's product page served by a single-product template carries no
 * build-host URL. Theme files travel with an exported site unchanged (export
 * search-replaces only the database), so the generated templates keep the
 * plan's asset tokens and attachment IDs, never this site's own URL.
 *
 * Regression for a store import: `templates/single-product-*.html`
 * held the product page's resolved Media Library and theme URLs.
 */
require __DIR__ . '/support/site-plan-materializer-harness.inc';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

require_once __DIR__ . '/fixtures/core-html-api.php';
require_once __DIR__ . '/fixtures/core-block-parser.php';
ssi_test_require_core_block_parser( require __DIR__ . '/fixtures/wordpress-core-root.php' );
function attachment_url_to_postid( $url ) {
	return $GLOBALS['portable_attachment_urls'][ $url ] ?? 0; }

// A minimal store: a home page and two catalog products whose pages show the
// shared logo (a theme asset), the product's own photo, which the catalog
// sideloads into the Media Library, and a badge resolved to a Media Library
// attachment.
$products = array();
$files    = array(
	'index.html'      => '<main><img src="/media/logo.png" alt="Logo"><h1>Home</h1></main>',
	'media/logo.png'  => 'logo bytes',
	'media/mango.png' => 'mango photo bytes',
	'media/lime.png'  => 'lime photo bytes',
	'media/badge.png' => 'badge bytes',
);
foreach ( array(
	'mango' => '<p>Bright and tropical.</p>',
	'lime'  => '<p>Zesty.</p><p>A second paragraph only this layout has.</p>',
) as $slug => $copy ) {
	$source            = 'products/' . $slug . '/index.html';
	$files[ $source ]  = '<main><img src="/media/logo.png" alt="Logo"><h1>' . ucfirst( $slug ) . '</h1><img src="/media/' . $slug . '.png" alt="' . ucfirst( $slug ) . ' can"><img src="/media/badge.png" alt="Organic">' . $copy . '<a href="/">Back home</a></main>';
	$products[ $slug ] = array(
		'id'                   => 'product-' . $slug,
		'name'                 => ucfirst( $slug ),
		'slug'                 => $slug,
		'regular_price'        => '3',
		'source_path'          => $source,
		'source_route'         => '/products/' . $slug,
		'whole_page_candidate' => 'blocks-engine/whole-page-candidate/v1',
		'images'               => array( array( 'src' => '/media/' . $slug . '.png' ) ),
	);
}
$plan = ( new ArtifactCompiler() )->compile(
	array(
		'entrypoint'           => 'index.html',
		'files'                => $files,
		'runtime_declarations' => array(
			array(
				'kind'        => 'entity_collection',
				'type'        => 'products',
				'source_path' => 'index.html',
				'payload'     => array(
					'schema'   => 'generic/products/v1',
					'entities' => array_values( $products ),
				),
			),
		),
	)
)->toArray()['source_reports']['wordpress_site_plan'];
$plan['plan_identity'] = WordPressSitePlan::planIdentity( $plan );

$runtime  = new Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime();
$register = static function ( array $blocks ) use ( &$register ): void {
	foreach ( $blocks as $block ) {
		if ( ! empty( $block['blockName'] ) && ! WP_Block_Type_Registry::get_instance()->is_registered( $block['blockName'] ) ) {
			WP_Block_Type_Registry::get_instance()->register( $block['blockName'], array() );
		}
		$register( $block['innerBlocks'] ?? array() );
	}
};
foreach ( array_merge( $plan['pages'], $plan['templates'], $plan['template_parts'] ) as $document ) {
	$register( $runtime->parseBlocks( $document['canonical_block_markup'] ?? '' ) );
}
$register( $runtime->parseBlocks( '<!-- wp:woocommerce/product-image-gallery /--><!-- wp:woocommerce/add-to-cart-form /-->' ) );

// Catalog seeding committed both products and sideloaded each photo.
$claims      = array();
$resolutions = array();
foreach ( $products as $slug => $product ) {
	$index = array_search( $product['source_path'], array_column( $plan['pages'], 'source_path' ), true );
	$assert( false !== $index && ! empty( $plan['pages'][ $index ]['whole_page_candidates'][0] ), 'Product page ' . $slug . ' is a whole-page candidate.' );
	$id       = wp_insert_post(
		array(
			'post_type'    => 'product',
			'post_name'    => $slug,
			'post_status'  => 'publish',
			'post_content' => ucfirst( $slug ) . ' description',
		),
		true
	);
	$claims[] = array_diff_key( $plan['pages'][ $index ]['whole_page_candidates'][0], array( 'schema' => true ) ) + array(
		'schema'               => Static_Site_Importer_Whole_Page_Handoff::SCHEMA,
		'status'               => 'committed',
		'destination_post_id'  => $id,
		'post_type'            => 'product',
		'document_destination' => 'template',
		'product_data'         => $product,
	);
}
foreach ( $plan['assets'] as $asset ) {
	if ( ! in_array( $asset['source_path'], array( 'media/mango.png', 'media/lime.png', 'media/badge.png' ), true ) ) {
		continue; // The logo and stylesheets stay theme assets.
	}
	$attachment = wp_insert_post(
		array(
			'post_type'   => 'attachment',
			'post_name'   => basename( $asset['source_path'], '.png' ),
			'post_status' => 'inherit',
		),
		true
	);
	$url                                           = home_url( '/wp-content/uploads/2026/12/' . basename( $asset['source_path'] ) );
	$GLOBALS['portable_attachment_urls'][ $url ]   = $attachment;
	$resolutions[ $asset['token'] ]                = array(
		'id'  => $attachment,
		'url' => $url,
	);
}
$assert( 3 === count( $resolutions ), 'Both catalog photos and the badge resolve to Media Library attachments.' );

$prepared = Static_Site_Importer_Site_Plan_Preparation::prepare(
	$plan,
	array(
		'slug'                        => 'portable-store',
		'whole_page_provider_results' => $claims,
	)
);
$assert( 'prepared' === $prepared['status'], 'Preparation: ' . json_encode( $prepared['errors'] ?? $prepared['status'] ) );
$prepared = Static_Site_Importer_Site_Plan_Preparation::bind_attachments( $prepared, $resolutions );
$assert( 'prepared' === $prepared['status'], 'Attachment binding: ' . json_encode( $prepared['errors'] ?? $prepared['status'] ) );
$prepared = Static_Site_Importer_Site_Plan_Preparation::admit_prepared( $prepared );
$receipt  = Static_Site_Importer_Site_Plan_Persistence::materialize_prepared( $prepared );
$assert( 'completed' === $receipt['status'], 'Materialization completes: ' . json_encode( $receipt['errors'] ?? $receipt['status'] ) );

$theme     = $GLOBALS['ssi_plan_root'] . '/portable-store';
$templates = array_map( 'basename', glob( $theme . '/templates/single-product*.html' ) );
sort( $templates );
$assert( 2 === count( $templates ) && in_array( 'single-product.html', $templates, true ) && 1 === count( preg_grep( '/^single-product-(?:mango|lime)\.html$/', $templates ) ), 'The default layout and a per-product layout are served by single-product templates: ' . implode( ', ', $templates ) );

// No theme file names this site's own host, in any URL form.
$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
$leaks = array();
$walk  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $theme, FilesystemIterator::SKIP_DOTS ) );
foreach ( $walk as $file ) {
	$content = (string) file_get_contents( (string) $file );
	if ( str_contains( $content, '//' . $host ) || str_contains( $content, '\\/\\/' . $host ) ) {
		$leaks[] = substr( (string) $file, strlen( $theme ) + 1 );
	}
}
sort( $leaks );
$assert( array() === $leaks, 'No theme file contains the build host ' . $host . ': ' . implode( ', ', $leaks ) );

// The templates keep the plan's portable references: the logo token, each
// product photo's token with its attachment ID, and relative internal links.
foreach ( $templates as $template ) {
	$markup = (string) file_get_contents( $theme . '/templates/' . $template );
	$assert( str_contains( $markup, '{{wordpress-site-plan:asset:' ), $template . ' keeps site-plan asset tokens.' );
	$assert( 1 === preg_match( '/\bwp-image-\d+\b/', $markup ), $template . ' binds Media Library images by attachment ID.' );
}

// Media Library binding runs after the handoff. A served template is a theme
// file, so it keeps its tokens: binding would write this host's upload URLs.
if ( ! function_exists( 'wp_insert_attachment' ) ) {
	function wp_insert_attachment( ...$args ) {
		throw new RuntimeException( 'A served template must not bind theme images to new Media Library attachments.' ); }
	function sanitize_file_name( $name ) {
		return $name; }
	function wp_upload_bits( ...$args ) {
		throw new RuntimeException( 'A served template must not upload theme images to the Media Library.' ); }
}
$served       = 'templates/' . $templates[0];
$before       = (string) file_get_contents( $theme . '/' . $served );
$media_state  = array(
	'theme'         => array( 'uri' => get_theme_root_uri() . '/portable-store' ),
	'theme_dir'     => $theme,
	'args'          => array( 'native_site_identity_evidence' => array( 'icon' => array( 'id' => 1 ) ) ),
	'ordered_pages' => array(
		array(
			'source_path'     => 'products/mango/index.html',
			'provider_owned'  => true,
			'served_template' => $served,
		),
	),
	'source_ids'    => array( 'products/mango/index.html' => 1 ),
	'plan'          => $prepared['plan'],
	'resolved'      => $prepared['resolved'],
	'diagnostics'   => array(),
);
file_put_contents( $theme . '/' . $served, $before . '<!-- wp:image --><figure class="wp-block-image"><img src="' . get_theme_root_uri() . '/portable-store/assets/media/logo.png" alt=""/></figure><!-- /wp:image -->' );
$media = Static_Site_Importer_Media_Library_Materializer::materialize( $media_state );
$assert( ! is_wp_error( $media ) && 0 === $media['bound_block_count'], 'Media Library binding leaves a served template unbound.' );
file_put_contents( $theme . '/' . $served, $before );

// The generic guard reports any theme file that names the build host.
$state = array(
	'theme_dir' => $theme,
	'applied'   => array(
		'files' => array(
			array( 'target_path' => 'templates/single-product.html' ),
			array( 'target_path' => 'assets/website/media/logo.png' ),
		),
	),
);
$assert( array() === Static_Site_Importer_Site_Plan_Persistence::build_host_theme_files( $state ), 'Guard: the portable theme has no build-host finding.' );
foreach ( array(
	'absolute URL' => '<img src="https://example.test/wp-content/uploads/2026/12/mango.png"/>',
	'JSON-escaped' => '<!-- wp:image {"url":"https:\/\/example.test\/wp-content\/uploads\/mango.png"} /-->',
	'protocol-relative' => '<a href="//example.test/shop/">Shop</a>',
) as $case => $leak ) {
	file_put_contents( $theme . '/templates/leak.html', $leak );
	$state['applied']['files'][] = array( 'target_path' => 'templates/leak.html' );
	$assert( array( 'templates/leak.html' ) === Static_Site_Importer_Site_Plan_Persistence::build_host_theme_files( $state ), 'Guard reports a theme file with a ' . $case . ' build-host reference.' );
}
foreach ( array( 'https://example.test.cdn.net/a.png', 'https://shop.example.test/a.png', '/wp-content/uploads/a.png' ) as $other ) {
	file_put_contents( $theme . '/templates/leak.html', '<img src="' . $other . '"/>' );
	$assert( array() === Static_Site_Importer_Site_Plan_Persistence::build_host_theme_files( $state ), 'Guard ignores another origin or a relative URL: ' . $other );
}
unlink( $theme . '/templates/leak.html' );

echo "PASS single-product templates carry no build host\n";
